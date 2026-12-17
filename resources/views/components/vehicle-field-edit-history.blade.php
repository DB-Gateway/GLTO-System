@props(['field', 'historyDetails' => []])
@php
    $entries = is_array($historyDetails) ? array_values($historyDetails) : [];
    $count = count($entries);
@endphp
@if($count > 0)
    <button type="button"
        class="vehicle-edit-history-hint"
        data-edit-history-field="{{ $field }}"
        data-edit-history-details="{{ json_encode($entries, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) }}"
        aria-haspopup="dialog"
        aria-controls="vehicle-field-edit-history-modal"
        aria-label="Show edit history for {{ \App\Services\LtoRecordEditHistoryService::fieldLabel($field) }}"
        title="Show previous values and edit date/time.">Edited{{ $count > 1 ? ' ('.$count.')' : '' }}</button>
@endif
