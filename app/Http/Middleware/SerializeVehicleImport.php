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
    public const LOCK_SECONDS = 300;

    public const WAIT_SECONDS = 10;

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user) {
            return $next($request);
        }

        if (function_exists('set_time_limit')) {
            @set_time_limit(self::LOCK_SECONDS);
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

        $areaLock = Cache::lock('vehicle-import-area:'.$area, self::LOCK_SECONDS);
        $userLock = Cache::lock('vehicle-import-user:'.$user->id, self::LOCK_SECONDS);
        $areaAcquired = false;
        $userAcquired = false;
        $released = false;

        $sessionId = ($request->route()?->locksFor() && $request->hasSession())
            ? $request->session()->getId()
            : null;
        $sessionBlockDriver = null;
        if ($sessionId !== null && $sessionId !== '' && app()->bound('session')) {
            try {
                $sessionBlockDriver = app('session')->blockDriver();
            } catch (\Throwable) {
                $sessionBlockDriver = null;
            }
        }

        register_shutdown_function(static function () use (
            &$released,
            &$areaAcquired,
            &$userAcquired,
            $areaLock,
            $userLock,
            $sessionId,
            $sessionBlockDriver
        ): void {
            if ($released) {
                return;
            }

            if ($userAcquired) {
                try {
                    $userLock->release();
                } catch (\Throwable) {
                }
            }

            if ($areaAcquired) {
                try {
                    $areaLock->release();
                } catch (\Throwable) {
                }
            }

            // A fatal error (e.g. PHP timeout or OOM) bypasses StartSession's finally block;
            // release the route session block lock held by this request so the user is not locked out.
            if ($sessionId !== null && $sessionId !== '') {
                try {
                    Cache::store($sessionBlockDriver)->lock('session:'.$sessionId)->forceRelease();
                } catch (\Throwable) {
                }
            }
        });

        try {
            // Serialize mutations per area AND user so multiple users in the same area cannot collide
            $areaLock->block(self::WAIT_SECONDS);
            $areaAcquired = true;

            $userLock->block(self::WAIT_SECONDS);
            $userAcquired = true;

            return $next($request);
        } catch (LockTimeoutException $exception) {
            throw ValidationException::withMessages([
                'token' => 'Another import action in your area is currently processing. Try again in a moment.',
            ]);
        } finally {
            $released = true;

            if ($userAcquired) {
                try {
                    $userLock->release();
                } catch (\Throwable) {
                }
            }

            if ($areaAcquired) {
                try {
                    $areaLock->release();
                } catch (\Throwable) {
                }
            }
        }
    }
}

