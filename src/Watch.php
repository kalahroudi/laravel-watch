<?php

namespace Kalahroudi\Watch;

use Closure;
use Throwable;
use Kalahroudi\Watch\Recorder\Entry;
use Kalahroudi\Watch\Recorder\Recorder;
use Kalahroudi\Watch\Recorder\Redactor;
use Kalahroudi\Watch\Recorder\Trace;

final class Watch
{
    private static ?Closure $authCallback = null;

    /**
     * Restrict dashboard access, same contract as Telescope::auth:
     * receives the request, returns a bool.
     */
    public static function auth(Closure $callback): void
    {
        static::$authCallback = $callback;
    }

    /**
     * @internal Used by the Authorize middleware.
     */
    public static function authorize(mixed ...$args): bool
    {
        if (static::$authCallback === null) {
            return false;
        }

        try {
            return (bool) (static::$authCallback)(...$args);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param  Closure(Entry): bool  $callback
     */
    public static function filter(Closure $callback): void
    {
        static::recorder()->filter($callback);
    }

    /**
     * @param  Closure(Entry): Entry  $callback
     */
    public static function redact(Closure $callback): void
    {
        app(Redactor::class)->using($callback);
    }

    /**
     * Register a resolver for the current user id.
     *
     * @param  Closure(): int|string|null  $callback
     */
    public static function user(Closure $callback): void
    {
        static::recorder()->resolveUserUsing($callback);
    }

    public static function start(string $type): Trace
    {
        return static::recorder()->start($type);
    }

    public static function record(Entry $entry): void
    {
        static::recorder()->record($entry);
    }

    public static function flush(): void
    {
        static::recorder()->flush();
    }

    private static function recorder(): Recorder
    {
        return app(Recorder::class);
    }
}
