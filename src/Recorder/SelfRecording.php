<?php

namespace Kalahroudi\Watch\Recorder;

use Illuminate\Http\Request;

/**
 * Decides whether an HTTP request belongs to Watch's own dashboard (or to
 * Livewire's machinery while it serves that dashboard) and must therefore
 * not be recorded at all — the whole trace is marked as not recorded, not
 * just its request entry.
 */
final class SelfRecording
{
    /**
     * Livewire 4 endpoints live under "livewire-<hash>" where the hash is
     * derived from the APP_KEY (see Livewire's EndpointResolver).
     */
    private const LIVEWIRE_PREFIX = 'livewire-[0-9a-f]+/';

    public static function shouldSuppress(Request $request): bool
    {
        $path = rtrim((string) $request->path(), '/');

        if (self::isWatchPath($path)) {
            return true;
        }

        if (self::isLivewireAssetPath($path)) {
            return true;
        }

        if (self::isLivewireUpdatePath($path)) {
            return self::livewireUpdateBelongsToWatch($request);
        }

        return false;
    }

    /**
     * Watch pages and assets: the whole path segment, so "watch" itself
     * never matches "watchdog".
     */
    public static function isWatchPath(string $path): bool
    {
        $prefix = trim((string) config('watch.path', 'watch'), '/');

        if ($prefix === '') {
            return false;
        }

        return $path === $prefix || str_starts_with($path, $prefix.'/');
    }

    private static function isLivewireAssetPath(string $path): bool
    {
        return preg_match('#^'.self::LIVEWIRE_PREFIX.'livewire(\.min)?\.js(\.map)?$#i', $path) === 1;
    }

    private static function isLivewireUpdatePath(string $path): bool
    {
        return preg_match('#^'.self::LIVEWIRE_PREFIX.'update$#i', $path) === 1;
    }

    /**
     * A Livewire update is only Watch's own traffic when the components in
     * the payload are watch.* components or the request was fired from a
     * page under the watch path.
     */
    private static function livewireUpdateBelongsToWatch(Request $request): bool
    {
        $referer = (string) $request->headers->get('referer', '');

        if ($referer !== '') {
            $refererPath = trim((string) (parse_url($referer, PHP_URL_PATH) ?: ''), '/');

            if (self::isWatchPath($refererPath)) {
                return true;
            }
        }

        foreach ((array) $request->json('components', []) as $component) {
            $name = self::componentName($component);

            if ($name !== null && str_starts_with($name, 'watch.')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return string|null
     */
    private static function componentName(mixed $component): ?string
    {
        if (! is_array($component)) {
            return null;
        }

        $snapshot = $component['snapshot'] ?? null;

        if (is_string($snapshot)) {
            $snapshot = json_decode($snapshot, true);
        }

        $name = is_array($snapshot) ? ($snapshot['memo']['name'] ?? null) : null;

        return is_string($name) && $name !== '' ? $name : null;
    }
}
