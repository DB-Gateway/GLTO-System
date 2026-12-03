<?php

namespace App\Http\Middleware;

use App\Services\RequestActivityLock;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class SerializeVehicleImport
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user) {
            return $next($request);
        }

        $lockService = app(RequestActivityLock::class);
        $area = $lockService->userArea($user);

        // Check if another user in the same area is currently importing/uploading vehicle records
        $conflict = $lockService->checkAreaImport($user);
        if ($conflict) {
            $otherUser = $conflict['user_name'] ?? 'Another user';
            $otherAction = $conflict['action'] ?? 'importing';
            throw ValidationException::withMessages([
                'file' => "Another user ({$otherUser}) in the {$area} area is currently {$otherAction} vehicle records. Please wait until they finish to avoid conflicts.",
                'token' => "Another user ({$otherUser}) in the {$area} area is currently {$otherAction} vehicle records. Please wait until they finish to avoid conflicts.",
            ]);
        }

        try {
            // Serialize mutations per area AND user so multiple users in the same area cannot collide
            return Cache::lock('vehicle-import-area:'.$area, 1800)
                ->block(10, function () use ($request, $next, $user) {
                    return Cache::lock('vehicle-import-user:'.$user->id, 1800)
                        ->block(10, fn () => $next($request));
                });
        } catch (LockTimeoutException $exception) {
            throw ValidationException::withMessages([
                'token' => 'Another import action in your area is currently processing. Try again in a moment.',
            ]);
        }
    }
}

