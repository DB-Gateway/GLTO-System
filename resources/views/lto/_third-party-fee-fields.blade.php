<div hidden aria-hidden="true">
    @foreach($composerRecords as $feeUnit)
        @php
            $providerPresets = [];
            foreach ($composerThirdPartyPayees as $provider) {
                $providerPresets[\App\Services\ThirdPartyFeeSchedule::key($provider)] = \App\Services\ThirdPartyFeeSchedule::forVehicle($feeUnit, $provider);
            }
        @endphp
        <span data-registration-fee-row="{{ $feeUnit->id }}" data-provider-presets="{{ json_encode($providerPresets) }}"></span>
    @endforeach
</div>
