@if($canRestartRegistration)
    <div class="transfer-resolution-choices" data-transfer-resolution>
        <a class="btn btn-primary" href="{{ route('lto.index', ['rfp_type' => 'registration', 'rfp_selected_record' => $transfer->lto_record_id]) }}">Open in RFP Registration</a>
        <p class="rfp-hint" style="margin:6px 0 0;">The vehicle is selected in the LTO table. Use its RFP Registration dropdown and Proceed button to continue.</p>
    </div>
@endif
