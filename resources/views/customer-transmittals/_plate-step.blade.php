@php
    $plateRecords = $linkedRecords->filter(fn ($record) => $record->requiresTwoTransmittals());
    $plateForms = $plateRecords->pluck('physicalPlateTransmittal')->filter()->unique('id')->values();
    $plateComplete = $plateRecords->isNotEmpty() && $plateRecords->every(fn ($record) => $record->hasPhysicalPlateTransmitted());
    $plateDestinationComplete = $plateRecords->isNotEmpty() && $plateRecords->every(fn ($record) => $record->hasCompletedTransmittal(auth()->user()));
    $platePending = $plateForms->contains(fn ($form) => !$form->isTransmitted());
    $waitingPlateCount = $plateRecords->filter(fn ($record) => !$record->has_physical_plate)->count();
    $plateHeader = \App\Models\CustomerTransmittal::headerFor(\App\Models\CustomerTransmittal::TYPE_PHYSICAL_PLATE, false, $transmittal->type);
@endphp
<div class="transmittal-step-container {{ $step2Locked ? 'transmittal-step-container--locked' : '' }} rfp-registration-file {{ $plateComplete ? 'has-document' : '' }}" data-transmittal-plate-step style="border:1px solid #e2e8f0;border-radius:8px;padding:16px;position:relative;">
    <span class="transmittal-step-label" style="background:#92400e;">STEP 2 · PHYSICAL PLATE</span>
    <div class="rfp-registration-file-heading">
        <strong>{{ $plateHeader }}</strong>
        <span>
            @if($step2Locked)
                Locked — Complete Step 1 first
            @elseif($plateDestinationComplete)
                Completed Transmittal
            @elseif($plateComplete)
                {{ $transmittal->isCncDestination() ? \App\Services\LtoRequestWorkflow::PENDING_TRANSMITTAL_CNC : \App\Services\LtoRequestWorkflow::PENDING_TRANSMITTAL_DEALER }}
            @elseif($platePending)
                Pending Signed Scan
            @elseif(!empty($readyPlateRecordIds))
                Ready to Prepare
            @else
                Awaiting Physical Plate Confirmation
            @endif
        </span>
    </div>

    @if($step2Locked)
        <div class="transmittal-step-lock-overlay" aria-hidden="true">
            <strong>Locked — Step 1 must be completed first</strong>
            <span>{{ $transmittal->isCncDestination() ? 'Upload the signed CNC transmittal scan, then wait for CNC to confirm Bank Transmittal.' : 'Upload the signed OR/CR transmittal scan, then have the dealer click Save Received Items for the first transmittal.' }}</span>
        </div>
        <p class="rfp-hint">{{ $transmittal->isCncDestination() ? 'Step 2 unlocks after CNC confirms Bank Transmittal for Step 1 and physical plate availability is confirmed.' : 'Step 2 unlocks after the dealer saves received items for Step 1 and physical plate availability is confirmed.' }}</p>
    @else
        @if($canPrint && !empty($readyPlateRecordIds))
            <a href="{{ route('customer-transmittals.create', ['record_ids' => $readyPlateRecordIds]) }}" class="btn btn-primary btn-sm" data-prepare-plate-transmittal>Prepare Physical Plate Transmittal</a>
        @endif
        @foreach($plateForms as $plateForm)
            <div class="rfp-registration-file {{ $plateForm->isTransmitted() ? 'has-document' : '' }}" data-plate-transmittal-card>
                <p class="rfp-hint">
                    <strong><a href="{{ route('customer-transmittals.show', $plateForm) }}">{{ $plateForm->reference() }}</a></strong>
                    &middot; {{ $plateForm->header() }}
                    &middot; {{ $plateForm->displayStatus(auth()->user()) === 'Transmitted' ? 'Completed Transmittal' : ($plateForm->isTransmitted() ? $plateForm->displayStatus(auth()->user()) : 'Pending Signed Scan') }}
                </p>
                @if($plateForm->isTransmitted())
                    <a href="{{ route('customer-transmittals.show', $plateForm) }}" class="btn btn-secondary btn-sm">View Physical Plate Transmittal</a>
                @elseif($canPrint)
                    <p class="rfp-hint">Review or print the follow-up form, collect signatures, then upload its signed scan here. Saved OR/CR receiving is preserved.</p>
                    <a href="{{ route('customer-transmittals.print', $plateForm) }}" class="btn btn-secondary btn-sm">View Follow-up Transmittal Form</a>
                    <form action="{{ route('customer-transmittals.upload', $plateForm) }}" method="POST" enctype="multipart/form-data" class="transmittal-signed-upload-form" data-plate-transmittal-upload>
                        @csrf
                        @if(!empty($returnRecordId))
                            <input type="hidden" name="return_record_id" value="{{ $returnRecordId }}">
                        @endif
                        @if(!empty($returnFrom))
                            <input type="hidden" name="from" value="{{ $returnFrom }}">
                        @endif
                        <div>
                            <label class="rfp-field-label" for="signedPlateTransmittalFile-{{ $plateForm->id }}">Signed Follow-up Transmittal File</label>
                            <p class="rfp-registration-drop-hint">Choose a signed scan. Accepted formats: PDF, JPG, or PNG &middot; Maximum 10 MB.</p>
                            <input type="file" name="document" id="signedPlateTransmittalFile-{{ $plateForm->id }}" class="form-control transmittal-file-input" accept="application/pdf,image/jpeg,image/png,.pdf,.jpg,.jpeg,.png" required>
                            <p class="rfp-registration-drop-hint" data-transmittal-upload-status role="status" aria-live="polite"></p>
                            @error('document')
                                <p class="rfp-registration-drop-error" role="alert">{{ $message }}</p>
                            @enderror
                        </div>
                        <div class="rfp-actions">
                            <button type="submit" class="btn btn-primary">Upload Signed Transmittal</button>
                        </div>
                    </form>
                @else
                    <p class="rfp-hint">Awaiting LTO Staff to upload the signed follow-up transmittal scan.</p>
                @endif
            </div>
        @endforeach
    @endif
</div>
