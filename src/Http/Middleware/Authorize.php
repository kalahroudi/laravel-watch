<?php

namespace Kalahroudi\Watch\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Kalahroudi\Watch\Watch;
use Throwable;

final class Authorize
{
    public function handle(Request $request, Closure $next): mixed
    {
        if (Watch::authorize($request)) {
            return $next($request);
        }

        try {
            if (Gate::check('viewWatch', [$request->user()])) {
                return $next($request);
            }
        } catch (Throwable) {
            //
        }

        abort(403);
    }
}
