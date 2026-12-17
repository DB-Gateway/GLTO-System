@php
    $embedded = $embedded ?? false;
    $embeddedCanUndoTransfer = false;
    if ($embedded && auth()->user()?->can('administer-processing-records')) {
        $embeddedCanUndoTransfer = collect(app(\App\Services\TransferTimeline::class)->steps($vehicleTransfers))
            ->contains(fn (array $step) => (int) ($step['transfer_id'] ?? 0) === (int) $transfer->id && ($step['show_undo'] ?? false));
    }
    $isCurrentAcceptedTransfer = $transfer->isAccepted() && ! $transfer->isReturnAccepted() && $record
        && (int) $record->latestAcceptedTransferRequest?->id === (int) $transfer->id
        && \App\Services\RfpRates::canonicalArea((string) $record->region) === \App\Services\RfpRates::canonicalArea($transfer->to_area);
    $canConfirmTransferPlate = $record && $user->can('manage-vehicle-records') && ! $record->isAwaitingTransfer()
        && $user->canAccessArea((string) $record->region)
        && ($record->latestAcceptedTransferRequest === null || $transfer->isReturnAccepted() || ($isCurrentAcceptedTransfer && $canEditVehicle));
    $transferredForms = isset($transferredForms)
        ? collect($transferredForms)->filter(fn ($f) => $f instanceof \App\Models\CustomerTransmittal && $f->isTransferred())->values()
        : collect();
    if ($transferredForms->isEmpty()) {
        $fallbackForm = $transferredForm ?? ($transfer->isAccepted() ? $transfer->resolvedReturnTransmittal() : null);
        if ($fallbackForm instanceof \App\Models\CustomerTransmittal && $fallbackForm->isTransferred()
            && ($canViewTransferredForm ?? app(\App\Services\CustomerTransmittalWorkflow::class)->visibleTransmittals($user)->whereKey($fallbackForm->id)->exists())) {
            $transferredForms = collect([$fallbackForm]);
        }
    }
    $undoableTransferredFormIds = isset($undoableTransferredFormIds)
        ? collect($undoableTransferredFormIds)
        : (($canUndoTransferredForm ?? false) && ($transferredForm ?? null) ? collect([$transferredForm->id => 0]) : collect());
    $signedTransferredForms = $transferredForms
        ->filter(fn ($form) => $form->isTransmitted() && filled($form->path))
        ->values();
    $canAcceptReturn = $canAcceptReturn ?? $transfer->canAcceptReturnBy($user);
    $isAwaitingReturn = $transfer->isAwaitingReturnAcceptance();
    $isReturnAccepted = $transfer->isReturnAccepted();
    $preservedSeriesCode = $record?->request_series_code ?: ($transfer->request_series_code ?? '');
    $displayTransferCsNo = $record && filled($record->cs_no) ? mb_strtoupper((string) $record->cs_no, 'UTF-8') : ('#'.$transfer->id);
    $registrationRequest = ! $embedded && $isCurrentAcceptedTransfer && $canEditVehicle
        ? $record->latestSubmittedRegistrationRfp()
        : null;
    $canOpenRegistrationRequest = $registrationRequest
        && app(\App\Services\LtoRequestWorkflow::class)->visibleRequests($user)->whereKey($registrationRequest->id)->exists();
@endphp
@if($user->can('view-area-transfers'))
<div class="transfer-show-page">
    <div class="transfer-show-heading">
        <div class="transfer-show-identity">
            <strong>{{ $transfer->from_area }} &rarr; {{ $transfer->to_area }}</strong>
            @if($isAwaitingReturn)
                <span class="badge transfer-status-badge rfp-status-awaiting-approval">Returned &middot; Awaiting Acceptance</span>
            @elseif($isReturnAccepted)
                <span class="badge transfer-status-badge rfp-status-transferred">Returned to {{ $transfer->from_area }}</span>
            @else
                @include('transfers._status', ['transferStatus' => $transfer->status])
            @endif
            @if($transfer->isAccepted() && !$isReturnAccepted)
                <span class="transfer-show-assignee">{{ $transfer->assignedTo ? 'Assigned to '.$transfer->assignedTo->name : 'Unassigned' }}</span>
            @endif
        </div>
        <div class="vehicle-show-actions rfp-actions transfer-show-actions">
            @unless($embedded)
                <x-back-link :fallback="route('transfers.index')" />
            @endunless
            @if($embeddedCanUndoTransfer)
                @php
                    $transferUndoPlan = app(\App\Services\AdminUndoPrerequisiteService::class)->forTransfer($transfer);
                    $transferStepBadge = $transferUndoPlan['step_label'] ?? null;
                    $transferUndoBlocker = $transferUndoPlan['blockers'][0] ?? null;
                @endphp
                @if($transferUndoPlan['allowed'])
                    <form method="POST" action="{{ route('transfers.admin.undo', $transfer) }}" data-confirm="Undo step {{ $transferStepBadge }} of this transfer?" data-confirm-title="Undo transfer step ({{ $transferStepBadge }})?" data-confirm-accept="Undo step" data-confirm-tone="warning" data-confirm-password style="margin:0;">
                        @csrf
                        <input type="hidden" name="state_token" value="{{ app(\App\Services\AdminTransferUndo::class)->stateToken($transfer) }}">
                        <button class="btn btn-secondary" type="submit" style="display:inline-flex;align-items:center;gap:6px;">
                            <span>Undo Last Transfer Step</span>
                            @if($transferStepBadge)
                                <span style="display:inline-flex;align-items:center;padding:1px 6px;border-radius:9999px;font-size:11px;font-weight:700;font-variant-numeric:tabular-nums;background:#eff6ff;color:#1d4ed8;border:1px solid #bfdbfe;">{{ $transferStepBadge }}</span>
                            @endif
                        </button>
                    </form>
                @else
                    <button class="btn btn-secondary" type="button" disabled title="Prerequisite: {{ $transferUndoPlan['blocker_summary'] }}" style="display:inline-flex;align-items:center;gap:6px;opacity:0.6;cursor:not-allowed;">
                        <span>Undo Last Transfer Step</span>
                        @if($transferStepBadge)
                            <span style="display:inline-flex;align-items:center;padding:1px 6px;border-radius:9999px;font-size:11px;font-weight:700;font-variant-numeric:tabular-nums;background:#fef3c7;color:#92400e;border:1px solid #fcd34d;">{{ $transferStepBadge }}</span>
                        @endif
                    </button>
                    @if($transferUndoBlocker)
                        <span style="display:inline-flex;align-items:center;gap:4px;font-size:11.5px;font-weight:600;color:#92400e;background:#fffbeb;border:1px solid #fde68a;border-radius:6px;padding:3px 8px;">
                            <span>Prerequisite: {{ $transferUndoBlocker['message'] }}</span>
                            @if(!empty($transferUndoBlocker['url']))
                                <a href="{{ $transferUndoBlocker['url'] }}" style="color:#b45309;text-decoration:underline;font-weight:700;">Open {{ $transferUndoBlocker['link_label'] ?: 'prerequisite' }} &rarr;</a>
                            @endif
                        </span>
                    @endif
                @endif
            @endif
            @can('administer-processing-records')
                <form method="POST" action="{{ route('transfers.admin.destroy', $transfer) }}" data-confirm="Delete transfer request {{ $transfer->request_series_code ?: '#'.$transfer->id }}? Vehicle record remains intact and can be restored from Activity Logs." data-confirm-title="Delete transfer request?" data-confirm-accept="Delete transfer" data-confirm-tone="danger" data-confirm-password style="margin:0;">
                    @csrf
                    @method('DELETE')
                    <button class="btn btn-secondary" type="submit" style="color:#dc2626;border-color:#fca5a5;">Delete Transfer</button>
                </form>
            @endcan

            @if($canAssign)
                <details class="transfer-show-assignment" data-snap-on-toggle=".transfer-show-assignment-panel" @if($errors->hasAny(['assigned_to', 'assignment_version'])) open data-snap-initial @endif>
                    <summary class="btn btn-secondary">{{ $transfer->assigned_to ? 'Reassign' : 'Assign' }}</summary>
                    <div class="transfer-show-assignment-panel">
                        @include('transfers._show-assignment')
                    </div>
                </details>
            @endif
            @if(!$embedded && $canEditVehicle && $record)
                <a href="{{ route('lto.edit', $record) }}" class="btn btn-secondary">Edit Vehicle</a>
            @endif
            @if(!$embedded && $canSubmitRegistrationRfp && $record)
                <a href="{{ route('lto.index', ['compose_record' => $record->id, 'compose_type' => 'registration']) }}" class="btn btn-primary">Submit RFP</a>
            @endif
            @if($canAcceptReturn && $record)
                <form method="POST" action="{{ route('transfers.accept-return') }}" style="margin:0;">
                    @csrf
                    <input type="hidden" name="transfer_ids[]" value="{{ $transfer->id }}">
                    <button type="submit" class="btn btn-primary" data-return-accept-submit>
                        Transmit
                    </button>
                </form>
            @endif
            @if($canPrepareTransferredTransmittal ?? false)
                <a href="{{ route('customer-transmittals.create', ['record_ids' => [$record->id], 'type' => \App\Models\CustomerTransmittal::TYPE_TRANSFERRED]) }}" class="btn btn-primary">Create Transmittal to {{ $transfer->from_area }} LTO</a>
            @endif
            @foreach($transferredForms as $rtForm)
                @php
                    $rtToArea = $rtForm->document_plan['to_area'] ?? $transfer->from_area;
                    $rtLabel = 'Transmittal to '.$rtToArea.' LTO'.($transferredForms->count() > 1 ? ' ('.$rtForm->reference().')' : '');
                    $rtIsSigned = $rtForm->isTransmitted() && filled($rtForm->path);
                    $rtModalId = 'transfer-return-transmittal-modal-'.$transfer->id.'-'.$rtForm->id;
                    $rtBtnClass = ($canPrepareTransferredTransmittal ?? false) ? 'btn btn-secondary' : 'btn btn-primary';
                @endphp
                @if($rtIsSigned)
                    <button type="button"
                            class="{{ $rtBtnClass }}"
                            data-transfer-return-modal-open="{{ $rtModalId }}"
                            aria-haspopup="dialog"
                            aria-controls="{{ $rtModalId }}"
                            aria-expanded="false">
                        {{ $rtLabel }}
                    </button>
                @else
                    <a href="{{ \App\Support\UnifiedShowUrl::forTransmittal($rtForm, $record ?? null, $user) }}" class="{{ $rtBtnClass }}">{{ $rtLabel }}</a>
                @endif
            @endforeach
            @if(!($canPrepareTransferredTransmittal ?? false) && $transferredForms->isEmpty() && $canOpenRegistrationRequest)
                <a href="{{ route('lto.show', ['record' => $record, 'section' => 'request', 'rfp_id' => $registrationRequest->id, 'from' => 'transfers']) }}#section-request" class="btn btn-primary">Open Registration Request</a>
            @endif
        </div>
    </div>

    <div @class(['vehicle-show-grid-container transfer-show-grid', 'is-embedded' => $embedded])>
        <div class="vehicle-main-column">
            @unless($embedded)
            <section class="table-card transfer-vehicle-information" aria-labelledby="transferVehicleTitle">
                <div class="transfer-vehicle-heading">
                    <h2 id="transferVehicleTitle" class="vehicle-section-title">Vehicle Information</h2>
                    @if($transfer->paymentRequest && $transfer->paymentRequest->records->count() > 1)
                        <span class="transfer-show-assignee">Vehicle 1 of {{ $transfer->paymentRequest->records->count() }} in request {{ $transfer->paymentRequest->rfp_number }}</span>
                    @endif
                </div>
                @if($record)
                    <dl class="vehicle-details-grid">
                        <div class="vehicle-detail-card">
                            <dt>Brand</dt>
                            <dd>{{ $record->brand ?: '-' }}</dd>
                        </div>
                        @foreach(\App\Support\VehicleFields::definitions() as $field => $definition)
                            @php
                                $value = $record->{$field};
                                if ($value instanceof \DateTimeInterface) {
                                    $value = $value->format('M d, Y');
                                } elseif ($field === 'cs_no' && filled($value)) {
                                    $value = mb_strtoupper((string) $value, 'UTF-8');
                                }
                            @endphp
                            <div class="vehicle-detail-card {{ $field === 'address' ? 'transfer-vehicle-wide-field' : '' }}">
                                <dt>{{ $definition['label'] }}</dt>
                                <dd @class(['transfer-vehicle-identifier' => in_array($field, ['cs_no', 'engine_no', 'chassis_no'], true)])>{{ filled($value) ? $value : '-' }}</dd>
                            </div>
                        @endforeach
                        @if($record->shouldShowPhysicalPlate())
                            <div class="vehicle-detail-card">
                                <dt>Physical Plate</dt>
                                <dd style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                                    @if($canConfirmTransferPlate)
                                        @include('components.physical-plate-confirmation', ['plateRecord' => $record])
                                    @else
                                        {{ $record->has_physical_plate ? 'Available' : 'Not available' }}
                                    @endif
                                </dd>
                            </div>
                        @endif
                    </dl>
                @else
                    <p class="transfer-show-empty">Vehicle information is no longer available.</p>
                @endif
            </section>
            @endunless

            <section class="table-card transfer-show-summary" aria-labelledby="transferDetailsTitle">
                <h2 id="transferDetailsTitle">Transfer details</h2>
                <dl class="vehicle-details-grid">
                    <div><dt>Request series</dt><dd>{{ $transfer->request_series_code ?: '-' }}</dd></div>
                    <div><dt>Requested by</dt><dd>{{ $transfer->requestedBy?->name ?: '-' }}</dd></div>
                    <div><dt>Requested on</dt><dd>{{ $transfer->created_at->copy()->timezone('Asia/Manila')->format('M d, Y · g:i A') }}</dd></div>
                    <div><dt>Assigned to</dt><dd>{{ $transfer->assignedTo?->name ?: 'Unassigned' }}</dd></div>
                    @if($isReturnAccepted)
                        <div><dt>Return accepted by</dt><dd>{{ $transfer->returnAcceptedBy?->name ?: ($transfer->from_area.' LTO') }}</dd></div>
                        <div><dt>Return accepted on</dt><dd>{{ $transfer->return_accepted_at?->copy()->timezone('Asia/Manila')->format('M d, Y · g:i A') ?: '-' }}</dd></div>
                    @endif
                    @if($transfer->paymentRequest)
                        <div><dt>Payment request</dt><dd>{{ $transfer->paymentRequest->rfp_number }}</dd></div>
                    @endif
                    @php
                        $siblingTransfers = $transfer->request_series_code
                            ? app(\App\Services\LtoRequestWorkflow::class)->visibleTransfers($user, 'all')
                                ->where('request_series_code', $transfer->request_series_code)
                                ->where('id', '!=', $transfer->id)
                                ->with('vehicle')
                                ->get()
                            : collect();
                    @endphp
                    
                </dl>
            </section>

            @include('transfers._reason')

            <section class="table-card transfer-attachments-card" id="transfer-attachments" aria-label="Transfer attachments" tabindex="-1">
                @include('transfers._documents', ['transfer' => $transfer])
            </section>

            @if($transfer->canBeDecidedBy($user))
                @php
                    $batchAcceptableTransfers = $batchAcceptableTransfers ?? collect([$transfer]);
                    $batchCount = $batchAcceptableTransfers->count();
                    $hasBatchAcceptableTransfers = $transfer->canBeAccepted() && $batchCount > 1;
                    $resolvedAcceptMode = $hasBatchAcceptableTransfers
                        ? (old('accept_mode', $defaultAcceptMode ?? 'individual') === 'batch' ? 'batch' : 'individual')
                        : 'individual';
                @endphp
                <section class="table-card transfer-review-card" id="transfer-review" aria-labelledby="transferReviewTitle">
                    <h2 id="transferReviewTitle">Review incoming transfer</h2>
                    <form method="POST" action="{{ route('transfers.accept', $transfer) }}" class="transfer-review-form" data-transfer-review-form data-snap-on-submit=".transfer-show-summary">
                        @csrf
                        <input type="hidden" name="return_to" value="transfer">
                        @if(request()->boolean('modal'))
                            <input type="hidden" name="modal" value="1">
                        @endif
                        @if($transfer->canBeAccepted())
                            @if($hasBatchAcceptableTransfers)
                                <input type="hidden" name="accept_mode" value="{{ $resolvedAcceptMode }}">
                                @foreach($batchAcceptableTransfers as $batchItem)
                                    <input type="hidden" name="batch_transfer_ids[]" value="{{ $batchItem->id }}" @if($resolvedAcceptMode !== 'batch') disabled @endif>
                                @endforeach
                            @else
                                <input type="hidden" name="accept_mode" value="individual">
                            @endif
                            <div class="transfer-form-field">
                                <label for="transfer_review_assignee" data-transfer-assignee-label
                                    data-individual-label="Assign LTO Staff ({{ $transfer->to_area }})"
                                    data-batch-label="Assign LTO Staff for Whole Batch ({{ $batchCount }} vehicles · {{ $transfer->to_area }})">
                                    <span data-transfer-assignee-label-text>{{ $resolvedAcceptMode === 'batch' ? "Assign LTO Staff for Whole Batch ({$batchCount} vehicles · {$transfer->to_area})" : "Assign LTO Staff ({$transfer->to_area})" }}</span> <span aria-hidden="true">*</span>
                                </label>
                                <select id="transfer_review_assignee" name="assigned_to" class="form-control" required aria-describedby="transfer_review_assignee_help">
                                    <option value="">Choose LTO Staff</option>
                                    @foreach($assignees as $assignee)
                                        <option value="{{ $assignee->id }}" @selected((string) old('assigned_to') === (string) $assignee->id)>{{ $assignee->name }}{{ $assignee->id === $user->id ? ' (Myself)' : '' }}</option>
                                    @endforeach
                                </select>
                                @error('assigned_to')<p class="transfer-field-error">{{ $message }}</p>@enderror
                                @error('transfer')<p class="transfer-field-error">{{ $message }}</p>@enderror
                            </div>
                        @endif
                        <div class="transfer-form-actions">
                            <button type="button" class="btn btn-secondary transfer-reject-button" data-transfer-reject-open aria-haspopup="dialog" aria-controls="transfer-reject-modal">Reject Transfer</button>
                            @if($transfer->canBeAccepted())
                                <button type="submit" class="btn btn-primary" data-transfer-accept-submit
                                    data-individual-label="Accept Transfer"
                                    data-batch-label="Accept Whole Batch ({{ $batchCount }})">
                                    {{ $resolvedAcceptMode === 'batch' ? "Accept Whole Batch ({$batchCount})" : 'Accept Transfer' }}
                                </button>
                            @endif
                        </div>
                    </form>

                    <div class="gls-modal" id="transfer-reject-modal" role="dialog" aria-modal="true" aria-hidden="true" aria-labelledby="transferRejectTitle" data-transfer-reject-modal @if($errors->has('response_notes')) data-reopen @endif>
                        <div class="modal-card">
                            <div class="modal-header">
                                <h3 class="modal-title" id="transferRejectTitle">Reject Transfer</h3>
                                <button type="button" class="modal-close" data-transfer-reject-close aria-label="Close rejection dialog">&times;</button>
                            </div>
                            <form method="POST" action="{{ route('transfers.reject', $transfer) }}" data-snap-on-submit=".transfer-show-summary" style="display:flex;flex-direction:column;min-height:0;">
                                @csrf
                                <input type="hidden" name="return_to" value="transfer">
                                @if(request()->boolean('modal'))
                                    <input type="hidden" name="modal" value="1">
                                @endif
                                <div class="modal-body">
                                    <div class="transfer-form-field" style="margin-bottom:0;">
                                        <label for="transfer_review_notes">Decision remarks / rejection reason</label>
                                        <textarea id="transfer_review_notes" name="response_notes" class="form-control transfer-reason-input" rows="6" maxlength="1000" placeholder="Explain your decision for the requesting area...">{{ old('response_notes') }}</textarea>
                                        @error('response_notes')<p class="transfer-field-error" role="alert">{{ $message }}</p>@enderror
                                    </div>
                                </div>
                                <div class="modal-footer">
                                    <button type="button" class="btn btn-secondary" data-transfer-reject-close>Cancel</button>
                                    <button type="submit" class="btn btn-secondary transfer-reject-button">Reject Transfer</button>
                                </div>
                            </form>
                        </div>
                    </div>
                </section>
                @push('scripts')
                <script>
                    (() => {
                        const modal = document.querySelector('[data-transfer-reject-modal]');
                        if (!modal) return;
                        let opener;
                        const open = trigger => {
                            opener = trigger;
                            modal.classList.add('open');
                            modal.setAttribute('aria-hidden', 'false');
                            modal.querySelector('textarea')?.focus();
                        };
                        const close = () => {
                            if (!modal.classList.contains('open')) return;
                            modal.classList.remove('open');
                            modal.setAttribute('aria-hidden', 'true');
                            opener?.focus();
                        };
                        document.querySelectorAll('[data-transfer-reject-open]').forEach(button => {
                            button.addEventListener('click', () => open(button));
                        });
                        modal.querySelectorAll('[data-transfer-reject-close]').forEach(button => {
                            button.addEventListener('click', close);
                        });
                        modal.addEventListener('click', event => {
                            if (event.target === modal) close();
                        });
                        document.addEventListener('keydown', event => {
                            if (event.key === 'Escape' && modal.classList.contains('open')) close();
                        });
                        if (modal.hasAttribute('data-reopen')) open(document.querySelector('[data-transfer-reject-open]'));
                    })();
                </script>
                @endpush
            @endif
        </div>

        @unless($embedded)
        <aside class="vehicle-timeline-column" aria-labelledby="transferTimelineTitle">
            <div class="rfp-timeline-guide-card transfer-show-timeline">
                <div class="rfp-timeline-guide-header">
                    <h2 id="transferTimelineTitle">Transfer timeline</h2>
                    <span>{{ $vehicleTransfers->count() }} {{ \Illuminate\Support\Str::plural('transfer', $vehicleTransfers->count()) }}</span>
                </div>
                @include('transfers._history-timeline', ['vehicleTransfers' => $vehicleTransfers, 'vertical' => true])
            </div>
        </aside>
        @endunless
    </div>

    @if($signedTransferredForms->isNotEmpty())
        @foreach($signedTransferredForms as $rtForm)
            @php
                $rtToArea = $rtForm->document_plan['to_area'] ?? $transfer->from_area;
                $rtFromArea = $rtForm->document_plan['from_area'] ?? $transfer->to_area;
                $rtModalId = 'transfer-return-transmittal-modal-'.$transfer->id.'-'.$rtForm->id;
                $signedReturnPreviewUrl = route('customer-transmittals.preview', $rtForm);
                $signedReturnDownloadUrl = route('customer-transmittals.preview', [$rtForm, 'download' => 1]);
                $signedReturnMime = strtolower((string) ($rtForm->mime_type ?? ''));
                $signedReturnExt = strtolower(pathinfo((string) ($rtForm->original_name ?: $rtForm->path), PATHINFO_EXTENSION));
                $signedReturnIsImage = str_starts_with($signedReturnMime, 'image/') || in_array($signedReturnExt, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true);
                $signedReturnModalTitleId = $rtModalId.'-title';
                $rtCanUndo = $undoableTransferredFormIds->has($rtForm->id);
            @endphp
            <div class="gls-modal rfp-document-modal" id="{{ $rtModalId }}" data-transfer-return-modal role="dialog" aria-modal="true" aria-hidden="true" aria-labelledby="{{ $signedReturnModalTitleId }}">
                <div class="modal-card rfp-document-modal-card">
                    <div class="modal-header">
                        <div>
                            <h3 class="modal-title" id="{{ $signedReturnModalTitleId }}">
                                Transmittal to {{ $rtToArea }} LTO &middot; {{ $rtForm->reference() }}
                            </h3>
                            <p class="rfp-hint" style="margin:2px 0 0 0;">
                                Signed transmittal uploaded by {{ $rtFromArea }} LTO
                                @if($rtForm->uploadedBy)
                                    ({{ $rtForm->uploadedBy->name }})
                                @endif
                                @if($rtForm->transmitted_at)
                                    &middot; {{ $rtForm->transmitted_at->copy()->timezone('Asia/Manila')->format('M d, Y, g:i A') }} PHT
                                @endif
                            </p>
                        </div>
                        <button type="button" class="modal-close" data-transfer-return-modal-close aria-label="Close signed transmittal preview">&times;</button>
                    </div>
                    <div class="modal-body rfp-document-modal-body printable-area">
                        @if($signedReturnIsImage)
                            <div style="text-align:center;">
                                <img src="{{ $signedReturnPreviewUrl }}" alt="{{ $rtForm->original_name ?: 'Signed transmittal '.$rtForm->reference() }}" style="max-width:100%;height:auto;border-radius:6px;box-shadow:0 2px 10px rgba(15,23,42,0.12);">
                            </div>
                        @else
                            <iframe src="{{ $signedReturnPreviewUrl }}" title="{{ $rtForm->original_name ?: 'Signed transmittal '.$rtForm->reference() }}" style="width:100%;min-height:74vh;border:0;border-radius:6px;background:#ffffff;"></iframe>
                        @endif
                    </div>
                    <div class="modal-footer rfp-actions">
                        @if($rtCanUndo)
                            <form method="POST" action="{{ route('customer-transmittals.undo', $rtForm) }}"
                                  data-confirm="Undo this signed transmittal upload? The scan will be removed and the upload box will reappear."
                                  data-confirm-title="Undo signed transmittal?"
                                  data-confirm-accept="Undo upload"
                                  data-confirm-tone="warning"
                                  style="margin:0;margin-right:auto;">
                                @csrf
                                @if($record)
                                    <input type="hidden" name="return_record_id" value="{{ $record->id }}">
                                @endif
                                <button type="submit" class="btn btn-secondary">Undo</button>
                            </form>
                        @endif
                        <a href="{{ $signedReturnDownloadUrl }}" class="btn btn-primary" data-loading-skip>Download Signed File</a>
                        <a href="{{ $signedReturnPreviewUrl }}" target="_blank" rel="noopener" class="btn btn-secondary">Open in New Tab</a>
                        <button type="button" class="btn btn-secondary" data-transfer-return-modal-close>Close</button>
                    </div>
                </div>
            </div>
        @endforeach
        @pushOnce('scripts', 'transfer-return-transmittal-modal')
        <script>
        (() => {
            const modals = [...document.querySelectorAll('[data-transfer-return-modal]')];
            modals.forEach(currentModal => {
                if (!currentModal.id || currentModal.dataset.transferReturnModalBound === '1') return;
                currentModal.dataset.transferReturnModalBound = '1';
                const openButtons = [...document.querySelectorAll(`[data-transfer-return-modal-open="${currentModal.id}"]`)];
                const closeButtons = [...currentModal.querySelectorAll('[data-transfer-return-modal-close]')];
                let activeOpener = openButtons[0] || null;

                const open = trigger => {
                    activeOpener = trigger || activeOpener;
                    currentModal.classList.add('open');
                    currentModal.setAttribute('aria-hidden', 'false');
                    openButtons.forEach(btn => btn.setAttribute('aria-expanded', 'true'));
                    currentModal.querySelector('[data-transfer-return-modal-close]')?.focus();
                };
                const close = () => {
                    if (!currentModal.classList.contains('open')) return;
                    currentModal.classList.remove('open');
                    currentModal.setAttribute('aria-hidden', 'true');
                    openButtons.forEach(btn => btn.setAttribute('aria-expanded', 'false'));
                    activeOpener?.focus?.();
                };

                openButtons.forEach(btn => btn.addEventListener('click', () => open(btn)));
                closeButtons.forEach(btn => btn.addEventListener('click', close));
                currentModal.addEventListener('click', event => {
                    if (event.target === currentModal) close();
                });
                document.addEventListener('keydown', event => {
                    if (event.key === 'Escape' && currentModal.classList.contains('open')) close();
                });
            });
        })();
        </script>
        @endPushOnce
    @endif
</div>
@endif
