@php
    $rehistroMode = (bool) ($isRehistro ?? false);
    $withPlate = (bool) ($plateRequestColumn ?? false);
    $columnWidths = match (true) {
        $rehistroMode && $withPlate => [3.5, 7, 10, 5.5, 8.5, 11.5, 9, 8, 9.5, 9.5, 9, 9],
        $rehistroMode => [3.5, 7.5, 11.5, 6, 10, 12.5, 10, 9, 10, 10, 10],
        $withPlate => [3.5, 6, 8.5, 4.5, 6.5, 8, 7, 6.5, 4.5, 5, 6.5, 6.5, 9.5, 8.5, 9],
        default => [3.5, 6, 9, 5, 7.5, 9.5, 8.5, 7, 5, 5, 7, 7, 10, 10],
    };
@endphp
<colgroup>
    @foreach($columnWidths as $columnWidth)
        <col style="width:{{ $columnWidth }}%">
    @endforeach
</colgroup>
<thead>
    <tr>
        <th scope="col" style="width:{{ $columnWidths[0] }}%">NO.</th>
        <th scope="col" style="width:{{ $columnWidths[1] }}%">BRANCH</th>
        <th scope="col" style="width:{{ $columnWidths[2] }}%">CUSTOMER</th>
        <th scope="col" style="width:{{ $columnWidths[3] }}%">CS</th>
        <th scope="col" style="width:{{ $columnWidths[4] }}%">ENGINE</th>
        <th scope="col" style="width:{{ $columnWidths[5] }}%">CHASSIS</th>
        <th scope="col" style="width:{{ $columnWidths[6] }}%">MODEL</th>
        <th scope="col" style="width:{{ $columnWidths[7] }}%;text-align:right">LTO</th>
        @if($rehistroMode)
            <th scope="col" style="width:{{ $columnWidths[8] }}%;text-align:right;white-space:nowrap">SERVICE FEE</th>
            <th scope="col" style="width:{{ $columnWidths[9] }}%;text-align:right;white-space:nowrap">CONVENIENCE</th>
            @if($withPlate)
                <th scope="col" style="width:{{ $columnWidths[10] }}%;text-align:right">PLATE REQUEST</th>
            @endif
            <th scope="col" style="width:{{ $columnWidths[$withPlate ? 11 : 10] }}%;text-align:right">TOTAL</th>
        @else
            <th scope="col" style="width:{{ $columnWidths[8] }}%;text-align:right">PNP</th>
            <th scope="col" style="width:{{ $columnWidths[9] }}%;text-align:right">MISC</th>
            <th scope="col" style="width:{{ $columnWidths[10] }}%;text-align:right;white-space:nowrap">PNP(SOP)</th>
            <th scope="col" style="width:{{ $columnWidths[11] }}%;text-align:right;white-space:nowrap">LTO(SOP)</th>
            <th scope="col" style="width:{{ $columnWidths[12] }}%;text-align:right;white-space:nowrap">CONVENIENCE</th>
            @if($withPlate)
                <th scope="col" style="width:{{ $columnWidths[13] }}%;text-align:right">PLATE REQUEST</th>
            @endif
            <th scope="col" style="width:{{ $columnWidths[$withPlate ? 14 : 13] }}%;text-align:right">TOTAL</th>
        @endif
    </tr>
</thead>
