@if($transfer->isAccepted())
    <section class="transfer-assignment-card" aria-labelledby="assignment-heading-{{ $transfer->id }}">
        <div class="transfer-assignment-header">
            <div>
                <h3 id="assignment-heading-{{ $transfer->id }}">Transfer assignment</h3>
                <p>Assigned to: <strong>{{ $transfer->assignedTo?->name ?? 'Unassigned' }}</strong></p>
                @if($transfer->assigned_at)
                    <p>Updated by {{ $transfer->assignedBy?->name ?? 'Supervisor' }} on {{ $transfer->assigned_at->format('M d, Y h:i A') }}</p>
                @endif
            </div>
        </div>
        @if($transfer->canBeAssignedBy($user))
            <p>Only the assigned staff member can access this unit. Supervisors retain access to manage and reassign it.</p>
            <div class="transfer-assignment-actions">
                <form method="POST" action="{{ route('transfers.assign', $transfer) }}" class="transfer-assignment-form">
                    @csrf
                    <input type="hidden" name="assignment_version" value="{{ $transfer->assignment_version }}">
                    <label for="transfer-assignee-{{ $transfer->id }}">{{ $transfer->assigned_to ? 'Reassign to' : 'Assign to' }}</label>
                    <select id="transfer-assignee-{{ $transfer->id }}" name="assigned_to" class="form-control" required>
                        <option value="">Choose a staff member or yourself</option>
                        @foreach($assignees as $assignee)
                            <option value="{{ $assignee->id }}" @selected((int) $transfer->assigned_to === (int) $assignee->id)>{{ $assignee->name }}{{ $assignee->id === $user->id ? ' (Myself)' : '' }}</option>
                        @endforeach
                    </select>
                    <button type="submit" class="btn btn-primary">{{ $transfer->assigned_to ? 'Reassign' : 'Assign transfer' }}</button>
                </form>
                @if(count($transfer->assignment_history ?? []) > 0)
                    <form method="POST" action="{{ route('transfers.assignment.undo', $transfer) }}">
                        @csrf
                        <input type="hidden" name="assignment_version" value="{{ $transfer->assignment_version }}">
                        <button type="submit" class="btn btn-secondary">Undo last assignment</button>
                    </form>
                @endif
            </div>
            @if(! $transfer->assigned_to)
                <p>No staff member has access until this transfer is assigned.</p>
            @endif
        @elseif($user->can('transfer-area-requests') && $user->assignedArea() === \App\Services\RfpRates::canonicalArea($transfer->to_area))
            <p>Assignments are available for the current accepted transfer once any pending transfer is resolved.</p>
        @endif
    </section>
@endif
