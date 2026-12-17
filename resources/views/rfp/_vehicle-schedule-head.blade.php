@php
    $rehistroMode = (bool) ($isRehistro ?? false);
    $withRegistrationFees = (bool) ($includeRegistrationFees ?? true);
    $withPlate = (bool) ($plateRequestColumn ?? false);
    $withBalancePlate = (bool) ($balancePlateColumn ?? false);
    $withPenalty = (bool) ($penaltyColumn ?? false);
    $withOtherFee = (bool) ($otherFeeColumn ?? false);

    $columns = [
        ['label' => 'NO.', 'weight' => 3.5, 'align' => 'left', 'nowrap' => false],
        ['label' => 'BRANCH', 'weight' => $rehistroMode ? 7.5 : 6.0, 'align' => 'left', 'nowrap' => false],
        ['label' => 'CUSTOMER', 'weight' => $rehistroMode ? 11.5 : 9.0, 'align' => 'left', 'nowrap' => false],
        ['label' => 'CS', 'weight' => $rehistroMode ? 6.0 : 5.0, 'align' => 'left', 'nowrap' => false],
        ['label' => 'ENGINE', 'weight' => $rehistroMode ? 10.0 : 7.5, 'align' => 'left', 'nowrap' => false],
        ['label' => 'CHASSIS', 'weight' => $rehistroMode ? 12.5 : 9.5, 'align' => 'left', 'nowrap' => false],
        ['label' => 'MODEL', 'weight' => $rehistroMode ? 10.0 : 8.5, 'align' => 'left', 'nowrap' => false],
    ];
    if ($withRegistrationFees) {
        $columns[] = ['label' => 'LTO', 'weight' => $rehistroMode ? 9.0 : 7.0, 'align' => 'right', 'nowrap' => false];
        if ($rehistroMode) {
            $columns[] = ['label' => 'SERVICE FEE', 'weight' => 10.0, 'align' => 'right', 'nowrap' => true];
            $columns[] = ['label' => 'CONVENIENCE', 'weight' => 10.0, 'align' => 'right', 'nowrap' => true];
        } else {
            $columns[] = ['label' => 'PNP', 'weight' => 5.0, 'align' => 'right', 'nowrap' => false];
            $columns[] = ['label' => 'MISC', 'weight' => 5.0, 'align' => 'right', 'nowrap' => false];
            $columns[] = ['label' => 'PNP(SOP)', 'weight' => 7.0, 'align' => 'right', 'nowrap' => true];
            $columns[] = ['label' => 'LTO(SOP)', 'weight' => 7.0, 'align' => 'right', 'nowrap' => true];
            $columns[] = ['label' => 'CONVENIENCE', 'weight' => 10.0, 'align' => 'right', 'nowrap' => true];
        }
    }
    if ($withPlate) {
        $columns[] = ['label' => 'PLATE REQUEST', 'weight' => 8.5, 'align' => 'right', 'nowrap' => false];
    }
    if ($withBalancePlate) {
        $columns[] = ['label' => 'BALANCE PLATE', 'weight' => 8.5, 'align' => 'right', 'nowrap' => false];
    }
    if ($withPenalty) {
        $columns[] = ['label' => 'PENALTY', 'weight' => 7.5, 'align' => 'right', 'nowrap' => false];
    }
    if ($withOtherFee) {
        $columns[] = ['label' => 'OTHER FEES', 'weight' => 7.5, 'align' => 'right', 'nowrap' => false];
    }
    $columns[] = ['label' => 'TOTAL', 'weight' => 9.5, 'align' => 'right', 'nowrap' => false];

    $totalWeight = array_sum(array_column($columns, 'weight'));
    $columnWidths = array_map(fn ($col) => round(($col['weight'] / $totalWeight) * 100, 2), $columns);
@endphp
<colgroup>
    @foreach($columnWidths as $columnWidth)
        <col style="width:{{ $columnWidth }}%">
    @endforeach
</colgroup>
<thead>
    <tr>
        @foreach($columns as $colIdx => $col)
            <th scope="col" style="width:{{ $columnWidths[$colIdx] }}%{{ $col['align'] === 'right' ? ';text-align:right' : '' }}{{ $col['nowrap'] ? ';white-space:nowrap' : '' }}">{{ $col['label'] }}</th>
        @endforeach
    </tr>
</thead>
