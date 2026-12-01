<?php

namespace Kalahroudi\Watch\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Kalahroudi\Watch\Recorder\Recorder;
use Kalahroudi\Watch\Recorder\SelfRecording;

/**
 * Runs first in the global middleware stack: when the request belongs to
 * Watch's own dashboard (or Livewire's machinery serving it), recording is
 * disabled for the entire trace before anything else executes.
 */
final class SuppressSelfMonitoring
{
    public function handle(Request $request, Closure $next): mixed
    {
        Recorder::quiet(function () use ($request): void {
            if (SelfRecording::shouldSuppress($request)) {
                app(Recorder::class)->suppress();
            }
        });

        return $next($request);
    }
}
