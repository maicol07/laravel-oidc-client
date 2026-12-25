<?php

namespace Maicol07\OIDCClient\Http;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;

/**
 * The state replaces the CSRF token on the callback. The OIDC client compares it with
 * the one stored at login, but would also accept a request when both are missing.
 */
class OIDCStateMiddleware
{
    public function handle(Request $request, Closure $next): mixed
    {
        if ($request->hasAny(['code', 'id_token']) && ! $request->filled('state')) {
            throw new TokenMismatchException('Missing OIDC state.');
        }

        return $next($request);
    }
}
