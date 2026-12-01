<?php

namespace Kalahroudi\Watch\Listeners;

use Illuminate\Foundation\Http\Events\RequestHandled;
use Kalahroudi\Watch\Recorder\Entry;
use Kalahroudi\Watch\Recorder\Recorder;

final class RecordRequest
{
    public function handle(RequestHandled $event): void
    {
        Recorder::quiet(function () use ($event): void {
            $request = $event->request;
            $path = (string) $request->path();

            if ($this->ignored($path)) {
                return;
            }

            $route = $request->route();
            $method = strtoupper($request->getMethod());
            $name = $method.' '.($route !== null ? '/'.ltrim($route->uri(), '/') : 'unmatched');

            $startedAt = defined('LARAVEL_START') ? (float) LARAVEL_START : null;
            $recorder = app(Recorder::class);
            $duration = $startedAt !== null
                ? (microtime(true) - $startedAt) * 1000
                : $recorder->root()?->elapsedMs();

            $recorder->record(new Entry(
                type: Entry::TYPE_REQUEST,
                name: $name,
                status: (string) $event->response->getStatusCode(),
                durationMs: $duration,
                payload: [
                    'route_name' => $route?->getName(),
                    'action' => $route?->getActionName(),
                    'ip' => $request->ip(),
                    'url' => $request->url(),
                    'peak_memory' => memory_get_peak_usage(true),
                    'query_count' => RecordQuery::$count,
                ],
            ));

            RecordQuery::$count = 0;

            $recorder->flush();
        });
    }

    private function ignored(string $path): bool
    {
        foreach ([...(array) config('watch.ignore_paths', []), (string) config('watch.path', 'watch')] as $prefix) {
            $prefix = trim((string) $prefix, '/');

            if ($prefix !== '' && ($path === $prefix || str_starts_with($path, $prefix.'/'))) {
                return true;
            }
        }

        return false;
    }
}
