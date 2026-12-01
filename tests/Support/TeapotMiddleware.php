<?php

namespace Kalahroudi\Watch\Tests\Support;

use Closure;
use Illuminate\Http\Request;

final class TeapotMiddleware
{
    public function handle(Request $request, Closure $next): mixed
    {
        abort(418);
    }
}
