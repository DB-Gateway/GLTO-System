@props(['placement' => 'login'])

<div class="{{ $placement }}-version" title="Gateway GLS v{{ config('app.version') }}">v{{ config('app.version') }}</div>
