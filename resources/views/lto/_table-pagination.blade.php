@php
    $pageSizeOptions = array_unique([12, 25, 50, 100, $rows->perPage()]);
    sort($pageSizeOptions);
    $paginationAction = $actionRoute ?? route('lto.index');
    $paginationSelectId = $pageSizeId ?? 'ltoPageSize';
@endphp
<div class="gls-pagination-footer unified-table-footer">
    <form method="GET" action="{{ $paginationAction }}" class="unified-page-size-form">
        @foreach(request()->except(['page', 'units_page', 'per_page']) as $name => $value)
            @foreach((array) $value as $item)
                @if(is_scalar($item))
                    <input type="hidden" name="{{ $name }}{{ is_array($value) ? '[]' : '' }}" value="{{ $item }}">
                @endif
            @endforeach
        @endforeach
        <input type="hidden" name="page" value="1">
        <label for="{{ $paginationSelectId }}">
            Show
            <select id="{{ $paginationSelectId }}" name="per_page" class="form-control" data-table-page-size aria-label="Vehicles per page">
                @foreach($pageSizeOptions as $pageSize)
                    <option value="{{ $pageSize }}" @selected($rows->perPage() === $pageSize)>{{ $pageSize }}</option>
                @endforeach
            </select>
            rows
        </label>
        <button type="submit" class="btn btn-secondary btn-sm">Apply</button>
    </form>
    {{ $rows->onEachSide(1)->links('pagination.gls', ['resultLabel' => 'rows', 'alwaysShowNavigation' => true]) }}
</div>
