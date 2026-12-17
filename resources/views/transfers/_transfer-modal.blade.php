@php
    $user = auth()->user();
    $isVehicle = isset($record);
    $target = $isVehicle ? $record : ($rfp ?? null);
    $activeTransfer = $target?->activeTransferRequest;
    $isDestinationSupervisor = $activeTransfer?->canBeDecidedBy($user) ?? false;
@endphp

@if($target)
    {{-- Transfer Status Indication Badge (Transfer initiation is available exclusively on Area Transfers) --}}
    @if($activeTransfer || $target->transfer_status === \App\Models\AreaTransferRequest::STATUS_AWAITING_APPROVAL)
        <div style="display: inline-flex; align-items: center; gap: 8px; flex-wrap: wrap;">
            @if($showPendingBadge ?? true)
                @include('transfers._pending-badge', ['target' => $target])
            @endif
            @if($isDestinationSupervisor)
                @if($activeTransfer->canBeAccepted())
                    <a href="{{ \App\Support\UnifiedShowUrl::forTransfer($activeTransfer, $record ?? null, auth()->user(), ['from' => 'transfers'], '#transfer-review') }}" class="btn btn-primary" style="background: #059669; border-color: #059669;">Review and Assign Staff</a>
                @endif
                <form method="POST" action="{{ route('transfers.reject', $activeTransfer) }}" style="display: inline;" data-confirm="Reject this transfer?" data-confirm-title="Reject transfer" data-confirm-accept="Reject transfer" data-confirm-tone="danger">
                    @csrf
                    <button type="submit" class="btn btn-secondary" style="color: #dc2626; border-color: #fecaca; background: #fef2f2;">
                        Reject
                    </button>
                </form>
            @endif
            @if($activeTransfer && $activeTransfer->canBeCancelledBy($user))
                <form method="POST" action="{{ route('transfers.cancel', $activeTransfer) }}" style="display: inline;" data-confirm="Are you sure you want to cancel this transfer request?" data-confirm-title="Cancel transfer" data-confirm-accept="Cancel transfer" data-confirm-tone="warning">
                    @csrf
                    <button type="submit" class="btn btn-secondary" style="font-size: 11px; padding: 4px 10px; color: #dc2626; border-color: #fca5a5; background: #fff;">
                        Cancel Transfer
                    </button>
                </form>
            @endif
        </div>
    @elseif($target->transfer_status === 'Transferred')
        @if($showTransferredBadge ?? true)
            @include('transfers._transferred-badge', ['target' => $target])
        @endif
    @elseif($target->transfer_status === 'Cancelled')
        <span class="badge" style="background-color: #f1f5f9; color: #475569; border: 1px solid #cbd5e1; font-weight: 700; padding: 5px 10px; font-size: 12px; border-radius: 4px;">
            Transfer Cancelled
        </span>
    @endif
@endif
