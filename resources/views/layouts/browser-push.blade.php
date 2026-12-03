@php
    $pushConfig = [
        'configured' => \App\Services\WebPushService::configured(),
        'publicKey' => config('webpush.public_key'),
        'userId' => (string) auth()->id(),
        'workerUrl' => url('/notification-worker.js'),
        'subscribeUrl' => route('notifications.push.store'),
        'unsubscribeUrl' => route('notifications.push.destroy'),
        'iconUrl' => asset('images/gateway-logo.png'),
    ];
@endphp
<script id="browserPushConfig" type="application/json">@json($pushConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)</script>
<script src="{{ asset('js/notifications.js') }}?v={{ filemtime(public_path('js/notifications.js')) }}" defer></script>
<script src="{{ asset('js/browser-push.js') }}?v={{ filemtime(public_path('js/browser-push.js')) }}" defer></script>
