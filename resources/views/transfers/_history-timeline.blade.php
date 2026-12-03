@php($historySteps = app(\App\Services\TransferTimeline::class)->steps($vehicleTransfers))
<div class="step-timeline {{ ($vertical ?? false) ? 'rfp-guide-timeline transfer-timeline-vertical' : 'timeline-horizontal transfer-timeline-compact' }}">
    @foreach($historySteps as $step)
        <div class="timeline-step-item step-{{ $step['status'] }}" data-transfer-step="{{ $step['step_number'] }}">
            <div class="step-node {{ ($step['transfer_rejected'] ?? false) ? 'failed' : $step['status'] }}" aria-hidden="true">{{ $step['step_number'] }}</div>
            <div class="step-card {{ $step['status'] === 'current' ? 'is-current' : '' }}">
                <div class="step-title">Step {{ $step['step_number'] }}: {{ $step['transfer_phase_title'] ?? $step['title'] }}</div>
                @if(!empty($step['transfer_context']['route']))<div class="step-details">{{ $step['transfer_context']['route'] }}</div>@endif
                <div class="step-actor">{{ $step['actor'] }}</div>
                @if($step['date_time'])<div class="transfer-step-date">{{ $step['date_time'] }}</div>@endif
                <div class="step-details">{{ $step['role_label'] }}</div>
                @include('components.transfer-timeline-details', ['step' => $step])
                @can('administer-processing-records')
                    @php($undoTransfer = $vehicleTransfers->firstWhere('id', $step['transfer_id']))
                    @if($undoTransfer && ($step['show_undo'] ?? false))
                        <form method="POST" action="{{ route('transfers.admin.undo', $undoTransfer) }}" data-confirm="Undo the latest step of this transfer?" data-confirm-title="Undo transfer step?" data-confirm-accept="Undo step" data-confirm-tone="warning" data-confirm-password>
                            @csrf
                            <input type="hidden" name="state_token" value="{{ app(\App\Services\AdminTransferUndo::class)->stateToken($undoTransfer) }}">
                            <button class="btn btn-secondary" type="submit">Undo Last Transfer Step</button>
                        </form>
                    @endif
                @endcan
            </div>
        </div>
    @endforeach
</div>
