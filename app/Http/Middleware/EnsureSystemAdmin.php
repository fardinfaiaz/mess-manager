<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureSystemAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user() || ! $request->user()->isSystemAdmin()) {
            abort(403, 'Only the Global System Administrator can access this area.');
        }

        return $next($request);
    }
}
