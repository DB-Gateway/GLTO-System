@php
    $paths = [
        'layers' => 'm12 3 9 5-9 5-9-5 9-5Zm-9 9 9 5 9-5M3 16l9 5 9-5',
        'car' => 'M3 14l1.5-4.5A2 2 0 0 1 6.4 8h11.2a2 2 0 0 1 1.9 1.5L21 14v4H3v-4Zm0 0h18M6 18v2m12-2v2M6 14h.01M18 14h.01',
        'plus-circle' => 'M12 8v8m-4-4h8m5 0a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z',
        'send' => 'm22 2-7 20-4-9-9-4L22 2ZM22 2 11 13',
        'alert-circle' => 'M12 8v4m0 4h.01M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z',
        'calendar' => 'M8 2v4m8-4v4M3 10h18M5 4h14a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2Zm3 10h3m-3 4h6',
        'document' => 'M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8l-6-6Zm0 0v6h6M8 13h8m-8 4h5',
        'transfer' => 'M4 7h15m0 0-4-4m4 4-4 4M20 17H5m0 0 4 4m-4-4 4-4',
        'clock' => 'M12 7v5l3 2m6-2a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z',
        'check-circle' => 'm8 12 3 3 5-6m5 3a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z',
        'wallet' => 'M20 8V5a2 2 0 0 0-2-2H5a3 3 0 0 0 0 6h15a1 1 0 0 1 1 1v9a2 2 0 0 1-2 2H5a3 3 0 0 1-3-3V6m19 7h-5v4h5m-3-2h.01',
        'arrow-up-right' => 'M7 17 17 7M7 7h10v10',
        'refresh' => 'M20 7v5h-5M4 17v-5h5m-4-4a7 7 0 0 1 12-3l3 3M4 16l3 3a7 7 0 0 0 12-3',
        'shield' => 'm12 3 8 3v6c0 5-8 9-8 9s-8-4-8-9V6l8-3Zm-4 9 3 3 5-6',
        'archive' => 'M4 8h16v12H4V8ZM3 3h18v5H3V3Zm6 9h6',
        'search' => 'm21 21-5-5m2-6a8 8 0 1 1-16 0 8 8 0 0 1 16 0Z',
        'sliders' => 'M4 21v-7m0-4V3m8 18V11m0-4V3m8 18v-3m0-4V3M1 14h6m2-7h6m2 11h6',
        'chevron-down' => 'm6 9 6 6 6-6',
        'minus' => 'M5 12h14',
        'edit' => 'm16 3 5 5M4 16 17 3a3 3 0 0 1 4 4L8 20l-5 1 1-5Z',
        'download' => 'M12 3v12m-5-5 5 5 5-5M4 16v5h16v-5',
    ];
@endphp
<svg class="{{ $iconClass ?? '' }}" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="{{ $paths[$icon] ?? $paths['document'] }}"/></svg>
