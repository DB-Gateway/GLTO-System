<form method="POST" action="{{ route('transfers.assign', $transfer) }}" data-snap-on-submit=".transfer-show-summary">
    @csrf
    <input type="hidden" name="return_to" value="transfer">
    @if(request()->boolean('modal'))
        <input type="hidden" name="modal" value="1">
    @endif
    <input type="hidden" name="assignment_version" value="{{ $transfer->assignment_version }}">
    <label for="detailTransferAssignee">Assign to</label>
    <select id="detailTransferAssignee" name="assigned_to" class="form-control" required>
        <option value="">Choose staff or yourself</option>
        @foreach($assignees as $assignee)
            <option value="{{ $assignee->id }}" @selected((int) $transfer->assigned_to === (int) $assignee->id)>{{ $assignee->name }}{{ $assignee->id === $user->id ? ' (Myself)' : '' }}</option>
        @endforeach
    </select>
    <button type="submit" class="btn btn-primary">Save assignment</button>
</form>
@if(count($transfer->assignment_history ?? []) > 0)
    <form method="POST" action="{{ route('transfers.assignment.undo', $transfer) }}" data-snap-on-submit=".transfer-show-summary">
        @csrf
        <input type="hidden" name="return_to" value="transfer">
        @if(request()->boolean('modal'))
            <input type="hidden" name="modal" value="1">
        @endif
        <input type="hidden" name="assignment_version" value="{{ $transfer->assignment_version }}">
        <button type="submit" class="btn btn-secondary">Undo last assignment</button>
    </form>
@endif
