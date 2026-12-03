<?php

use App\Http\Middleware\RequireActiveAccount;
use App\Http\Middleware\RequirePasswordChange;
use App\Http\Middleware\SetTunnelResponseContentLength;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(
            at: ['127.0.0.1', '::1'],
            headers: Request::HEADER_X_FORWARDED_HOST | Request::HEADER_X_FORWARDED_PROTO,
        );

        if (PHP_SAPI === 'cli-server') {
            $middleware->append(SetTunnelResponseContentLength::class);
        }

        $middleware->web(append: [RequireActiveAccount::class, RequirePasswordChange::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (HttpException $exception, Request $request) {
            if ($exception->getStatusCode() === 419
                && $request->isMethod('POST')
                && $request->routeIs('logout')
                && ! $request->expectsJson()) {
                if ($request->user()) {
                    // A stale token must never sign out an authenticated session.
                    return redirect()->route('dashboard')
                        ->with('error', 'Your sign-out session was refreshed. Please click Log Out again.');
                }

                return redirect()->route('login');
            }

            if ($exception->getStatusCode() === 419
                && $request->isMethod('POST')
                && $request->is('login')
                && ! $request->expectsJson()) {
                return redirect()->route('login')
                    ->withInput($request->only('login', 'username', 'email', 'remember'))
                    ->withErrors([
                        'login' => 'Your sign-in session was refreshed. Please enter your password and try again.',
                    ]);
            }
        });
    })->create();
