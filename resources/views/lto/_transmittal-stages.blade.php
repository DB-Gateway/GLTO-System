@pushOnce('styles', 'transmittal-stage-styles')
    <link rel="stylesheet" href="{{ asset('css/transmittal-stages.css') }}?v={{ filemtime(public_path('css/transmittal-stages.css')) }}">
@endPushOnce
@pushOnce('scripts', 'transmittal-stage-scripts')
    <script src="{{ asset('js/transmittal-stages.js') }}?v={{ filemtime(public_path('js/transmittal-stages.js')) }}" defer></script>
@endPushOnce
@php
    $isDealerViewer = auth()->user()->isDealers();
    $isCncStageViewer = auth()->user()->isCNC();
    $transmittalWorkflow = app(\App\Services\CustomerTransmittalWorkflow::class);
    $visibleSteps = $isCncStageViewer
        ? $dealerTransmittalSteps->filter(fn ($step) => ($step['destination'] ?? '') === 'CNC')->values()
        : $dealerTransmittalSteps;
    $plannedStepItems = $visibleSteps->map(function ($step) use ($selectedDealerStep, $transmittalWorkflow, $isDealerViewer) {
        $stepRole = $step['destination'];
        $stepRoleAllowed = $stepRole === 'CNC' ? auth()->user()->isCNC() : $isDealerViewer;
        $stepForm = $step['form'];
        $stepSigned = $stepForm?->isTransmitted() ?? false;
        $stepFormVisible = !$stepForm
            || $transmittalWorkflow->visibleTransmittals(auth()->user())->whereKey($stepForm->id)->exists();
        $stepCanOpen = $stepRoleAllowed && $stepFormVisible && $stepSigned && $step['blocker'] === null
            && ($stepRole === 'CNC' || $step['available']);
        $active = $stepCanOpen && $selectedDealerStep && ($selectedDealerStep['destination'] === $step['destination']) && ($selectedDealerStep['number'] === $step['number']);
        $stepAccessMessage = !$stepRoleAllowed
            ? "This transmittal is only for {$stepRole} users."
            : (!$stepFormVisible
                ? ($stepRole === 'CNC' ? 'This CNC transmittal is not available to your account.' : 'This transmittal is not available to your account.')
                : ($step['blocker'] ?? (!$stepSigned
                    ? 'This transmittal is locked. LTO has not yet uploaded the signed transmittal file.'
                    : 'This step is not available yet. '.$step['status'].'.')));

        return $step + [
            'role' => $stepRole,
            'role_allowed' => $stepRoleAllowed,
            'signed' => $stepSigned,
            'form_visible' => $stepFormVisible,
            'can_open' => $stepCanOpen,
            'active' => $active,
            'access_message' => $stepAccessMessage,
        ];
    });
    $dealerOnlyStepCount = $dealerTransmittalSteps->reject(fn ($step) => !empty($step['independent']))->count();
    $legacyOrCrUnlocked = (bool) ($record->customerTransmittal?->isTransmitted() ?? false);
    $legacyPlateUnlocked = $record->hasPhysicalPlateTransmitted()
        && ($record->hasDealerPlateOnlyReceipt() || $record->dealerOrCrReceiptComplete());
    $transmittalStagesLocked = $plannedStepItems->isNotEmpty()
        ? !$plannedStepItems->contains(fn ($step) => $step['can_open'])
        : ($twoStageTransmittal ? (!$legacyOrCrUnlocked && !$legacyPlateUnlocked) : !$legacyOrCrUnlocked);
@endphp
<section @class(['table-card', 'vehicle-transmittal-stages', 'is-transmittal-locked' => $transmittalStagesLocked])
         aria-labelledby="transmittal-stages-title"
         data-transmittal-stages
         data-stage="{{ $transmittalStage }}"
         @if($transmittalStagesLocked) data-transmittal-stages-locked="true" @endif>
    <div class="vehicle-transmittal-stages-heading">
        <h3 id="transmittal-stages-title">{{ $isCncStageViewer ? 'CNC Bank Transmittal' : ($plannedStepItems->isNotEmpty() ? 'Document Transmittals' : ($twoStageTransmittal ? 'OR/CR & Physical Plate Transmittal' : 'OR/CR Plate Transmittal')) }}</h3>
        @if($transmittalStagesLocked)
            <span class="vehicle-transmittal-lock-badge" data-transmittal-stages-lock-badge>
                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="10" width="16" height="11" rx="2"/><path d="M8 10V7a4 4 0 1 1 8 0v3"/></svg>
                Locked · Awaiting Signed Transmittal
            </span>
        @endif
    </div>
    @if($plannedStepItems->isNotEmpty())
        <nav class="vehicle-transmittal-stage-switch vehicle-transmittal-stage-switch--planned" aria-label="Transmittal process">
            @foreach($plannedStepItems as $step)
                @php
                    $stepRole = $step['role'];
                    $stepForm = $step['form'];
                    $stepCanOpen = $step['can_open'];
                    $active = $step['active'];
                    $showCompletion = $isDealerViewer && $step['confirmed'];
                @endphp
                @if($stepCanOpen)
                    <a href="{{ $stepRole === 'CNC'
                        ? route('customer-transmittals.show', $stepForm)
                        : route('lto.show', array_filter(['record' => $record, 'section' => request()->boolean('modal') ? 'vehicle' : null, 'transmittal_stage' => $step['stage'], 'from' => $navFrom ?? null, 'modal' => request()->boolean('modal') ? 1 : null])) }}"
                       @if($stepRole === 'CNC' && request()->boolean('modal')) target="_blank" rel="noopener" @endif
                       @class(['vehicle-transmittal-stage-option', 'vehicle-transmittal-stage-option--complete' => $showCompletion, 'is-active' => $active])
                       @if($active) aria-current="page" @endif
                       data-transmittal-receiving-step="{{ $step['number'] }}" data-destination="{{ $step['destination'] }}"
                       data-transmittal-stage-link="{{ $stepRole === 'CNC' ? $stepForm->id : $step['stage'] }}">
                @else
                    <button type="button"
                            @class(['vehicle-transmittal-stage-option', 'vehicle-transmittal-stage-option--restricted', 'vehicle-transmittal-stage-option--locked', 'vehicle-transmittal-stage-option--complete' => $showCompletion])
                            aria-haspopup="dialog"
                            data-transmittal-step-locked="true"
                            data-transmittal-step-message="{{ $step['access_message'] }}"
                            data-transmittal-receiving-step="{{ $step['number'] }}" data-destination="{{ $step['destination'] }}">
                @endif
                    <strong class="vehicle-transmittal-stage-option-header">
                        @unless($stepCanOpen)
                            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="10" width="16" height="11" rx="2"/><path d="M8 10V7a4 4 0 1 1 8 0v3"/></svg>
                        @endunless
                        <span>{{ $step['destination'] }}</span>
                    </strong>
                    <span>{{ $step['title'] }}</span>
                    <small>{{ $step['blocker'] ?? $step['status'] }}</small>
                    @if($showCompletion)
                        <x-processing-icon icon="check-circle" icon-class="vehicle-transmittal-stage-check" />
                    @endif
                @if($stepCanOpen)
                    </a>
                @else
                    </button>
                @endif
            @endforeach
        </nav>
        @if($selectedDealerStep && ($selectedDealerStep['form']?->isTransmitted() ?? false) && $transmittalWorkflow->visibleTransmittals(auth()->user())->whereKey($selectedDealerStep['form']->id)->exists())
            <div class="vehicle-transmittal-stage-summary" data-transmittal-stage-summary>
                <a href="{{ route('customer-transmittals.show', $selectedDealerStep['form']) }}" @if(request()->boolean('modal')) target="_blank" rel="noopener" @endif>{{ $selectedDealerStep['form']->reference() }} · View signed transmittal</a>
            </div>
        @endif
    @elseif($twoStageTransmittal)
        @php
            $legacyStages = [
                'or_cr' => [
                    'label' => 'OR/CR Transmittal',
                    'unlocked' => $legacyOrCrUnlocked,
                    'message' => 'This step is locked. LTO has not yet uploaded the signed transmittal file.',
                ],
                'plate' => [
                    'label' => 'With Physical Plate',
                    'unlocked' => $legacyPlateUnlocked,
                    'message' => !$legacyOrCrUnlocked
                        ? 'This step is locked. LTO has not yet uploaded the signed transmittal file.'
                        : (!$record->dealerOrCrReceiptComplete() && !$record->hasDealerPlateOnlyReceipt()
                            ? 'Complete OR/CR receiving in the first transmittal before opening Physical Plate receiving.'
                            : 'This step is locked. LTO has not yet uploaded the signed Physical Plate transmittal file.'),
                ],
            ];
        @endphp
        <nav class="vehicle-transmittal-stage-switch" aria-label="Transmittal process">
            @foreach($legacyStages as $stage => $stageConfig)
                @if($stageConfig['unlocked'])
                    <a href="{{ route('lto.show', array_filter(['record' => $record, 'section' => request()->boolean('modal') ? 'vehicle' : null, 'transmittal_stage' => $stage, 'from' => $navFrom ?? null, 'modal' => request()->boolean('modal') ? 1 : null])) }}"
                       @class(['is-active' => $transmittalStage === $stage])
                       @if($transmittalStage === $stage) aria-current="page" @endif data-transmittal-stage-link="{{ $stage }}">{{ $stageConfig['label'] }}</a>
                @else
                    <button type="button"
                            class="vehicle-transmittal-stage-option--restricted vehicle-transmittal-stage-option--locked"
                            aria-haspopup="dialog"
                            data-transmittal-step-locked="true"
                            data-transmittal-step-message="{{ $stageConfig['message'] }}">
                        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="10" width="16" height="11" rx="2"/><path d="M8 10V7a4 4 0 1 1 8 0v3"/></svg>
                        <span>{{ $stageConfig['label'] }}</span>
                    </button>
                @endif
            @endforeach
        </nav>
        @php($stageForm = $transmittalStage === 'plate' ? $record->physicalPlateTransmittal : $record->customerTransmittal)
        @php($stageFormVisible = $stageForm && $transmittalWorkflow->visibleTransmittals(auth()->user())->whereKey($stageForm->id)->exists())
        <div class="vehicle-transmittal-stage-summary" data-transmittal-stage-summary>
            @if($transmittalStage === 'or_cr')
                <strong>First transmittal · OR/CR</strong>
            @else
                <strong>Second transmittal · Physical Plate</strong>
                @unless($record->dealerOrCrReceiptComplete())
                    <p class="vehicle-transmittal-stage-note">Complete OR/CR receiving in the first transmittal before saving Physical Plate receiving.</p>
                @endunless
            @endif
            @if($stageFormVisible && $stageForm->isTransmitted())
                <a href="{{ route('customer-transmittals.show', $stageForm) }}" @if(request()->boolean('modal')) target="_blank" rel="noopener" @endif>{{ $stageForm->reference() }} · Signed scan uploaded</a>
            @elseif($stageFormVisible)
                <span class="vehicle-transmittal-stage-note">{{ $stageForm->reference() }} · Locked — Awaiting signed transmittal upload by LTO</span>
            @elseif($stageForm)
                <span class="vehicle-transmittal-stage-note">This transmittal is not available to your account.</span>
            @else
                <span class="vehicle-transmittal-stage-note">{{ $transmittalStage === 'plate' && !$record->has_physical_plate ? 'Awaiting physical plate confirmation' : 'Locked — Transmittal form not yet prepared or signed by LTO' }}</span>
            @endif
        </div>
    @else
        @if($legacyOrCrUnlocked)
            <p>OR/CR and Physical Plate are handled together in one transmittal and one receiving confirmation.</p>
        @else
            <p class="vehicle-transmittal-stage-note">Locked — OR/CR and Physical Plate transmittal will unlock once LTO uploads the signed transmittal file.</p>
        @endif
    @endif
</section>
