@php
    $hasDisplayLabel = isset($displayLabel);
    $statusLabel = $hasDisplayLabel ? (string) $displayLabel : \App\Support\WorkflowStatusLabel::for((string) $status);
    $statusKey = strtoupper(trim((string) $status));
    if (! $hasDisplayLabel) {
        if (in_array($statusKey, ['APPROVED', 'FOR APPROVAL', 'TO BE VERIFIED'], true)) {
            $statusLabel = 'Processing';
            $statusKey = 'PROCESSING';
        }
        if (in_array($statusKey, ['ON GOING', 'ONGOING', 'ON GOING REGISTRATION'], true)) {
            $statusLabel = 'On Going';
            $statusKey = 'ON GOING';
        }
    }
    $statusTone = match ($statusKey) {
        'REGISTRATION', 'FOR REQUEST', 'FOR_REQUEST', 'FOR RFP REGISTRATION' => 'teal',
        'FOR TRANSFER' => 'rose',
        'TRANSFER REJECTED' => 'red',
        'FUNDS REQUESTED', 'FUNDS REQ', 'FUNDS_REQUESTED', 'PROCESSING' => 'blue',
        'FOR OR/CR', 'SHORT PAYMENT', 'FOR SHORT PAYMENT', 'SHORT PAYMENT REQUESTED', 'SHORT_PAYMENT', 'FOR RFP SHORT PAYMENT', 'ON GOING', 'ONGOING', 'PARTIALLY COMPLETED', 'PARTIAL COMPLETED', 'PARTIALLY REGISTERED', 'PARTIAL', 'PENDING TRANSIT', 'INCOMPLETE TRANSMITTAL', 'PENDING TRANSMITTAL', 'PENDING TRANSMITTAL (LTO)', 'PENDING TRANSMITTAL (DEALER)', 'PENDING TRANSMITTAL (CNC)' => 'amber',
        'RELEASED', 'ENCODED' => 'purple',
        'PAID', 'ACCOMPLISHED', 'DONE', 'COMPLETED', 'TRANSMITTED' => 'green',
        'FINISHED', 'CLOSED', 'REGISTERED', 'COMPLETED REGISTRATION', 'CLOSED (OR/CR CONFIRMED)', 'REGISTERED (OR/CR CONFIRMED)', 'COMPLETED REGISTRATION (OR/CR CONFIRMED)' => 'cyan',
        default => null,
    };
    $statusBadgeClass = $statusTone
        ? 'status-card-tone-badge tone-'.$statusTone
        : ($fallbackClass ?? '');
    $staticStatusBadge = $statusTone === 'amber' || in_array($statusKey, ['FOR TRANSFER', 'TRANSFER REJECTED'], true);
@endphp
@if(!empty($statusUrl) && !$staticStatusBadge)
    <a href="{{ $statusUrl }}" class="badge {{ $statusBadgeClass }}" @style(['text-decoration: none' => in_array($statusKey, ['TRANSMITTED', 'COMPLETED'], true)])>{{ $statusLabel }}</a>
@else
    <span class="badge {{ $statusBadgeClass }}" @if($staticStatusBadge) data-static-status-badge data-loading-exempt style="cursor:default" @endif>{{ $statusLabel }}</span>
@endif
