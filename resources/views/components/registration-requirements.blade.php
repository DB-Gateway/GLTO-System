@if(!empty($step['requirements']))
    <dl class="rfp-requirements-checklist" aria-label="Registration requirements">
        @foreach($step['requirements'] as $label => $value)
            <div><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>
        @endforeach
    </dl>
@endif
@include('components.customer-transmittal-timeline', ['step' => $step])
@if(!empty($step['dealer_transfer']))
    <div class="dealer-transfer-summary">
        <strong>{{ $step['dealer_transfer']['title'] }}</strong>
        <p>{{ $step['dealer_transfer']['details'] }}</p>
    </div>
@endif
