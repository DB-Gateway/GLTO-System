@php
    $headerLabel = $field === 'yana_status' ? 'Status Uploaded' : $definition['label'];
    $isSortable = ($definition['sortable'] ?? true) !== false;
    $exportLabel = $field === 'region'
        ? (\App\Support\VehicleFields::exportDefinitions()[$field]['label'] ?? null) : null;
    $activeSort = $isSortable && request('sort_by') === $field;
    $currentDirection = request('sort_order') ?: (request()->filled('sort_by') ? 'asc' : 'desc');
    $nextDirection = $activeSort && $currentDirection === 'asc' ? 'desc' : 'asc';
    $sortUrl = $isSortable ? url()->current().'?'.http_build_query(array_merge(request()->except(['page', 'units_page']), [
        'sort_by' => $field,
        'sort_order' => $nextDirection,
    ])) : null;
@endphp
<th scope="col" data-sort-field="{{ $field }}" @if($field === 'yana_status') data-export-ignore @elseif($exportLabel) data-export-value="{{ $exportLabel }}" @endif @if($isSortable) aria-sort="{{ $activeSort ? ($currentDirection === 'asc' ? 'ascending' : 'descending') : 'none' }}" @endif>
    @if($isSortable)
        <a href="{{ $sortUrl }}" class="unified-sort-link" aria-label="Sort {{ $headerLabel }} {{ $nextDirection === 'asc' ? 'ascending' : 'descending' }}">
            <span>{{ $headerLabel }}</span>
            <span class="unified-sort-indicator" aria-hidden="true" data-export-content-ignore>{{ $activeSort ? ($currentDirection === 'asc' ? '↑' : '↓') : '↕' }}</span>
        </a>
    @else
        <span class="unified-sort-link" style="cursor:default;">
            <span>{{ $headerLabel }}</span>
        </span>
    @endif
</th>
