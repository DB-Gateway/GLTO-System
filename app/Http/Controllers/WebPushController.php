<?php

namespace App\Http\Controllers;

use App\Models\WebPushSubscription;
use App\Rules\BrowserPushEndpoint;
use App\Services\WebPushService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class WebPushController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        abort_unless(WebPushService::configured(), 503, 'Device notifications are not configured yet.');

        $data = $request->validate([
            'endpoint' => ['required', 'string', 'max:2048', new BrowserPushEndpoint],
            'keys' => ['required', 'array'],
            'keys.p256dh' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{87}=?$/'],
            'keys.auth' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{22}(==)?$/'],
        ]);
        $publicKey = base64_decode(strtr($data['keys']['p256dh'], '-_', '+/'), true);
        abort_unless(strlen($publicKey ?: '') === 65 && $publicKey[0] === "\x04", 422, 'Invalid subscription public key.');

        $token = $request->cookie(WebPushSubscription::COOKIE) ?: Str::random(64);
        $tokenHash = hash('sha256', $token);
        $endpointHash = hash('sha256', $data['endpoint']);

        // One browser subscription belongs to the account currently using that device.
        DB::transaction(function () use ($request, $data, $tokenHash, $endpointHash): void {
            WebPushSubscription::where('device_token_hash', $tokenHash)
                ->where('endpoint_hash', '!=', $endpointHash)->delete();
            // A new ID also invalidates queued jobs if this browser switches accounts and back again.
            WebPushSubscription::where('endpoint_hash', $endpointHash)
                ->where('user_id', '!=', $request->user()->id)->delete();
            WebPushSubscription::updateOrCreate(['endpoint_hash' => $endpointHash], [
                'user_id' => $request->user()->id,
                'endpoint' => $data['endpoint'],
                'public_key' => $data['keys']['p256dh'],
                'auth_token' => $data['keys']['auth'],
                'device_token_hash' => $tokenHash,
            ]);
        });

        return response()->json(['enabled' => true])->cookie(
            WebPushSubscription::COOKIE, $token, 60 * 24 * 365,
            config('session.path', '/'), config('session.domain'), $request->isSecure(), true, false, 'lax'
        );
    }

    public function destroy(Request $request): JsonResponse
    {
        $data = $request->validate(['endpoint' => ['sometimes', 'nullable', 'string', 'max:2048']]);
        $query = WebPushSubscription::where('user_id', $request->user()->id);
        if (! empty($data['endpoint'])) {
            $query->where('endpoint_hash', hash('sha256', $data['endpoint']))->delete();
        } elseif ($token = $request->cookie(WebPushSubscription::COOKIE)) {
            $query->where('device_token_hash', hash('sha256', $token))->delete();
        }

        return response()->json(['enabled' => false]);
    }
}
