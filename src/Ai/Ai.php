<?php

namespace Kalahroudi\Watch\Ai;

final class Ai
{
    /**
     * Watch's AI features are usable only when the Laravel AI SDK is
     * installed and watch.ai.enabled has not been turned off.
     */
    public static function enabled(): bool
    {
        return (bool) config('watch.ai.enabled', true) && class_exists(\Laravel\Ai\Ai::class);
    }
}
