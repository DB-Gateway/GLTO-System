<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequirePasswordChange
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->must_change_password
            && ! $request->routeIs('password.change', 'password.update', 'logout', 'logout.csrf-token')) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'You must change your temporary password before continuing.',
                    'password_change_url' => route('password.change'),
                ], 403);
            }

            return redirect()->route('password.change');
        }

        return $next($request);
    }
}
