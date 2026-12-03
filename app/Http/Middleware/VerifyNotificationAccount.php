<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VerifyNotificationAccount
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_if($request->hasHeader('X-GLPS-Account')
            && $request->header('X-GLPS-Account') !== (string) $request->user()->id,
            409, 'Your signed-in account changed. Please reload this page.');

        return $next($request);
    }
}
