@props(['fallback', 'returnTo' => null])

<a href="{{ $returnTo ?? $fallback }}" data-back-link @if($returnTo) data-back-return="{{ $returnTo }}" @endif {{ $attributes->class(['btn', 'btn-secondary']) }}>{{ $slot->isEmpty() ? '← Back' : $slot }}</a>
