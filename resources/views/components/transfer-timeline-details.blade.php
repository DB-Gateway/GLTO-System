@if(!empty($step['transfer_context']))
    @php
        $transferContext = $step['transfer_context'];
        $isTransferDetailTimeline = request()->routeIs('transfers.show');
    @endphp
    <div class="transfer-timeline-context {{ ($step['transfer_rejected'] ?? false) ? 'transfer-timeline-context-rejected' : '' }}" style="margin-top:10px;padding:12px;border:1px solid {{ ($step['transfer_rejected'] ?? false) ? '#fecaca' : '#e2e8f0' }};border-radius:8px;background:{{ ($step['transfer_rejected'] ?? false) ? '#fff7f7' : '#f8fafc' }};font-size:12px;line-height:1.6;overflow-wrap:anywhere;">
        <strong>{{ $transferContext['outcome'] }}</strong>
        @if(!empty($transferContext['requested_at']))<div>Requested: {{ $transferContext['requested_at'] }}</div>@endif
        @if(!empty($transferContext['reviewed_at']))<div>Reviewed: {{ $transferContext['reviewed_at'] }}</div>@endif
        @if(filled($transferContext['remarks'] ?? null))
            <div style="margin-top:8px;"><strong>{{ ($transferContext['outcome'] ?? '') === 'Cancelled' ? 'Cancellation remarks' : 'Request remarks' }}</strong><p style="margin:3px 0 0;white-space:pre-wrap;">{{ $transferContext['remarks'] }}</p></div>
        @endif
        @if(filled($transferContext['reason'] ?? null))
            <div style="margin-top:8px;"><strong>{{ ($step['transfer_rejected'] ?? false) ? 'Rejection reason' : 'Decision remarks' }}</strong><p style="margin:3px 0 0;white-space:pre-wrap;">{{ $transferContext['reason'] }}</p></div>
        @endif
        @if(!empty($transferContext['documents']))
            @if($isTransferDetailTimeline)
                <div style="margin-top:8px;"><a href="#transfer-attachments" class="transfer-attachments-jump"><strong>Attachments ({{ count($transferContext['documents']) }})</strong></a></div>
            @else
            <div style="margin-top:8px;"><strong>Attachments ({{ count($transferContext['documents']) }})</strong>
                <ul style="margin:4px 0 0;padding-left:18px;">
                    @foreach($transferContext['documents'] as $document)
                        <li>
                            @if(auth()->user()?->can('view-area-transfers'))
                                <a href="{{ $document['preview_url'] ?? $document['url'] }}" class="attachment-filename transfer-doc-preview-trigger"
                                   data-preview-url="{{ $document['preview_url'] ?? $document['url'] }}" data-download-url="{{ $document['url'] }}"
                                   data-preview-supported="{{ ($document['preview_supported'] ?? true) ? 'true' : 'false' }}"
                                   data-doc-title="Supporting document" data-filename="{{ $document['name'] }}"
                                   aria-label="View {{ $document['name'] }}" data-loading-skip>
                                    @if($document['is_image'] ?? false)
                                        <img src="{{ $document['preview_url'] }}" class="attachment-image-thumbnail" width="56" height="42" alt="" loading="lazy" decoding="async">
                                    @endif
                                    <span class="attachment-file-label"><x-attachment-icon :filename="$document['name']" :mime="$document['mime_type'] ?? ''" /><span>{{ $document['name'] }}</span></span>
                                </a>
                            @else
                                <span class="attachment-file-label"><x-attachment-icon :filename="$document['name']" :mime="$document['mime_type'] ?? ''" /><span>{{ $document['name'] }}</span></span>
                            @endif
                            <span>({{ $document['size'] }})</span>
                        </li>
                    @endforeach
                </ul>
            </div>
            @endif
            @if(auth()->user()?->can('view-area-transfers') && !request()->routeIs('transfers.*'))
                @once('transfer-history-document-viewer')
                    @push('scripts')
                        <x-document-viewer context="transfer" />
                    @endpush
                @endonce
            @endif
        @endif
        @if(auth()->user()?->can('view-area-transfers') && !$isTransferDetailTimeline)
            @php
                $unifiedTransferUrl = $transferContext['url'];
                $isUnifiedTransferAnchor = false;
                if (request()->routeIs('lto.show') && isset($record) && !empty($hasTransferSection) && !empty($transferContext['transfer_id'])) {
                    $activeTransferId = (int) ($transferSection['transfer']->id ?? 0);
                    if ($activeTransferId > 0 && $activeTransferId === (int) $transferContext['transfer_id']) {
                        $unifiedTransferUrl = '#section-transfer';
                        $isUnifiedTransferAnchor = true;
                    } elseif (isset($linkedTransfers) && $linkedTransfers->contains('id', (int) $transferContext['transfer_id'])) {
                        $unifiedTransferUrl = route('lto.show', [
                            'record' => $record,
                            'section' => 'transfer',
                            'transfer_id' => $transferContext['transfer_id'],
                            ...($navFromParams ?? []),
                        ]).'#section-transfer';
                    }
                }
            @endphp
            <a href="{{ $unifiedTransferUrl }}" @if($isUnifiedTransferAnchor) data-no-snap @endif style="display:inline-block;margin-top:8px;">View transfer &rarr;</a>
        @endif
    </div>
@endif
@foreach($step['transfer_history'] ?? [] as $transferHistoryStep)
    <div class="transfer-history-milestone" style="margin-top:10px;">
        <strong style="font-size:12px;">Transfer step {{ $transferHistoryStep['step_number'] ?? $loop->iteration }}: {{ $transferHistoryStep['title'] }}</strong>
        @include('components.transfer-timeline-details', ['step' => $transferHistoryStep])
    </div>
@endforeach
