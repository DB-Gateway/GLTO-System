@php
    $embedded = $embedded ?? false;
    $embeddedCanUndoTransfer = false;
    if ($embedded && auth()->user()?->can('administer-processing-records')) {
        $embeddedCanUndoTransfer = collect(app(\App\Services\TransferTimeline::class)->steps($vehicleTransfers))
            ->contains(fn (array $step) => (int) ($step['transfer_id'] ?? 0) === (int) $transfer->id && ($step['show_undo'] ?? false));
    }
@endphp
<div class="transfer-show-page">
    <div class="transfer-show-heading">
        <div class="transfer-show-identity">
            <strong>{{ $transfer->from_area }} &rarr; {{ $transfer->to_area }}</strong>
            @include('transfers._status', ['transferStatus' => $transfer->status])
            @if($transfer->isAccepted())
                <span class="transfer-show-assignee">{{ $transfer->assignedTo ? 'Assigned to '.$transfer->assignedTo->name : 'Unassigned' }}</span>
            @endif
        </div>
        <div class="vehicle-show-actions rfp-actions transfer-show-actions">
            @unless($embedded)
                <x-back-link :fallback="route('transfers.index')" />
            @endunless
            @if($embeddedCanUndoTransfer)
                <form method="POST" action="{{ route('transfers.admin.undo', $transfer) }}" data-confirm="Undo the latest step of this transfer?" data-confirm-title="Undo transfer step?" data-confirm-accept="Undo step" data-confirm-tone="warning" data-confirm-password style="margin:0;">
                    @csrf
                    <input type="hidden" name="state_token" value="{{ app(\App\Services\AdminTransferUndo::class)->stateToken($transfer) }}">
                    <button class="btn btn-secondary" type="submit">Undo Last Transfer Step</button>
                </form>
            @endif
           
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
                                    @if(auth()->user()->can('manage-vehicle-records') && !$record->isAwaitingTransfer())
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
                    @if($siblingTransfers->isNotEmpty())
                        <div style="grid-column: 1 / -1; margin-top: 6px; padding: 10px 14px; background: #e0e7ff; border-radius: 6px; font-size: 12px; color: #3730a3; display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                            <strong>Batch Transfer ({{ $siblingTransfers->count() + 1 }} vehicles in series {{ $transfer->request_series_code }}):</strong>
                            <span>Also transferred:
                                @foreach($siblingTransfers as $sibling)
                                    <a href="{{ $sibling->vehicle ? route('lto.show', [$sibling->vehicle, 'section' => 'transfer', 'transfer_id' => $sibling->id, 'from' => 'transfers']).'#section-transfer' : route('transfers.show', $sibling) }}" style="font-weight: 700; color: #4338ca; text-decoration: underline;">{{ $sibling->vehicle ? mb_strtoupper((string) $sibling->vehicle->cs_no, 'UTF-8') : '#'.$sibling->id }}</a>@if(!$loop->last), @endif
                                @endforeach
                            </span>
                        </div>
                    @endif
                </dl>
            </section>

            @include('transfers._reason')

            <section class="table-card transfer-attachments-card" id="transfer-attachments" aria-label="Transfer attachments" tabindex="-1">
                @include('transfers._documents', ['transfer' => $transfer])
            </section>

            @if($transfer->canBeDecidedBy($user))
                <section class="table-card transfer-review-card" id="transfer-review" aria-labelledby="transferReviewTitle">
                    <h2 id="transferReviewTitle">Review incoming transfer</h2>
                    @if($user->canViewRfpFees())
                        @include('transfers._acceptance-fees', ['transfer' => $transfer])
                    @endif
                    <p class="transfer-form-help">The next available destination request series code is assigned automatically when you accept.</p>
                    <form method="POST" action="{{ route('transfers.accept', $transfer) }}" class="transfer-review-form" data-snap-on-submit=".transfer-show-summary">
                        @csrf
                        <input type="hidden" name="return_to" value="transfer">
                        <div class="transfer-form-field">
                            <label for="transfer_review_notes">Decision remarks / rejection reason</label>
                            <textarea id="transfer_review_notes" name="response_notes" class="form-control transfer-reason-input" rows="6" maxlength="1000" placeholder="Explain your decision for the requesting area...">{{ old('response_notes') }}</textarea>
                        </div>
                        @if($transfer->canBeAccepted())
                            <div class="transfer-form-field">
                                <label for="transfer_review_assignee">Assign LTO Staff ({{ $transfer->to_area }}) <span aria-hidden="true">*</span></label>
                                <select id="transfer_review_assignee" name="assigned_to" class="form-control" required aria-describedby="transfer_review_assignee_help">
                                    <option value="">Choose LTO Staff</option>
                                    @foreach($assignees as $assignee)
                                        <option value="{{ $assignee->id }}" @selected((string) old('assigned_to') === (string) $assignee->id)>{{ $assignee->name }}{{ $assignee->id === $user->id ? ' (Myself)' : '' }}</option>
                                    @endforeach
                                </select>
                                <p class="transfer-form-help" id="transfer_review_assignee_help">Select an assignee before accepting this transfer.</p>
                                @error('assigned_to')<p class="transfer-field-error">{{ $message }}</p>@enderror
                            </div>
                        @endif
                        <div class="transfer-form-actions">
                            <button type="submit" class="btn btn-secondary transfer-reject-button" formaction="{{ route('transfers.reject', $transfer) }}" formnovalidate>Reject Request</button>
                            @if($transfer->canBeAccepted())
                                <button type="submit" class="btn btn-primary">Accept Transfer</button>
                            @endif
                        </div>
                    </form>
                </section>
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
</div>
