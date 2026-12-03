<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SetTunnelResponseContentLength
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $content = $response->getContent();

        // Dev Tunnels can leave PHP's close-delimited responses open.
        if ($request->isSecure()
            && ! $request->isMethod('HEAD')
            && ! $response->isInformational()
            && ! $response->isEmpty()
            && ! $response->headers->has('Content-Length')
            && ! $response->headers->has('Transfer-Encoding')
            && is_string($content)) {
            $response->headers->set('Content-Length', (string) strlen($content));
        }

        return $response;
    }
}
