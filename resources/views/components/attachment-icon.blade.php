@props(['filename', 'mime' => ''])
@php
    $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    $fileKind = match (true) {
        in_array(strtolower($mime), ['image/jpeg', 'image/png'], true) => 'image',
        strtolower($mime) === 'application/pdf' => 'pdf',
        in_array($extension, ['jpg', 'jpeg', 'png'], true) => 'image',
        $extension === 'pdf' => 'pdf',
        in_array($extension, ['doc', 'docx'], true) => 'word',
        in_array($extension, ['xls', 'xlsx'], true) => 'spreadsheet',
        default => 'attachment',
    };
    $iconColor = match ($fileKind) {
        'pdf' => '#dc2626',
        'word' => '#2563eb',
        'spreadsheet' => '#15803d',
        'image' => '#7c3aed',
        default => '#64748b',
    };
@endphp
@once
    @push('styles')
        <link rel="stylesheet" href="{{ asset('css/attachment-files.css') }}?v={{ filemtime(public_path('css/attachment-files.css')) }}">
    @endpush
@endonce
<svg class="attachment-file-icon" data-attachment-type="{{ $fileKind }}" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" style="color:{{ $iconColor }}" aria-hidden="true" focusable="false">
    @if($fileKind === 'image')
        <rect x="3" y="3" width="18" height="18" rx="2"/>
        <circle cx="8" cy="8" r="1.5"/>
        <path d="m21 15-5-5L5 21"/>
    @elseif($fileKind === 'attachment')
        <path d="m21 11-9 9a6 6 0 0 1-8.5-8.5l10-10a4 4 0 0 1 5.7 5.7l-10 10a2 2 0 0 1-2.8-2.8l9-9"/>
    @else
        <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8l-6-6Zm0 0v6h6"/>
        @if($fileKind === 'pdf')
            <path d="M9 18v-6h3a2 2 0 0 1 0 4H9"/>
        @elseif($fileKind === 'word')
            <path d="m7 12 2 6 3-5 3 5 2-6"/>
        @else
            <path d="M8 11h8v7H8zM8 14.5h8M12 11v7"/>
        @endif
    @endif
</svg>
