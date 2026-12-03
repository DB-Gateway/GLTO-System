{{-- Use real images so the pattern prints even when background graphics are disabled. --}}
<div class="rfp-security-watermark{{ isset($watermarkClass) ? ' '.$watermarkClass : '' }}" aria-hidden="true">
    @for($watermarkRow = 0; $watermarkRow < 72; $watermarkRow++)
        <div class="rfp-security-watermark-row">
            {{-- Join the main wordmark bounds (x: 130..574), excluding the PNG's transparent padding. --}}
            @for($watermarkColumn = 0; $watermarkColumn < 10; $watermarkColumn++)
                <img src="{{ $watermarkSource ?? asset(config('registration-documents.watermark', 'images/no-bg-gateway-logo-black.png')) }}" alt="" draggable="false" style="left: {{ round($watermarkColumn * 10.2983 - 3.0153, 4) }}%;">
            @endfor
        </div>
    @endfor
</div>
