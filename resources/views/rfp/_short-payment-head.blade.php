<thead>
    <tr>
        @foreach(($withoutPlateNumber ?? false)
            ? ['No.' => 4, 'CS Number' => 15, 'Customer' => 20, 'Other Request Type' => 18, 'Details' => 29, 'Amount' => 14]
            : (($additionalFeesOnly ?? false)
                ? ['No.' => 4, 'CS Number' => 14, 'Customer' => 18, 'Other Request Type' => 15, 'Plate Number' => 13, 'Details' => 22, 'Amount' => 14]
                : ['No.' => 4, 'CS Number' => 14, 'Customer' => 17, 'Other Request Type' => 16, 'Plate Number' => 14, 'Details' => 21, 'Amount' => 14]) as $heading => $columnWidth)
            <th style="width:{{ $columnWidth }}%;padding:5px;border:1px solid #666;text-align:{{ $loop->last ? 'right' : 'left' }};">{{ $heading }}</th>
        @endforeach
    </tr>
</thead>
