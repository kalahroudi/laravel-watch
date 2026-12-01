<?php

namespace Kalahroudi\Watch\Listeners;

use Illuminate\Database\Events\QueryExecuted;
use Kalahroudi\Watch\Recorder\Entry;
use Kalahroudi\Watch\Recorder\Recorder;

final class RecordQuery
{
    public static int $count = 0;

    /**
     * Queries that read or write Watch's own storage are never recorded,
     * no matter which connection they run on.
     */
    private const WATCH_TABLES = '/\bwatch_(events|issues|issue_comments|insights)\b/i';

    public function handle(QueryExecuted $event): void
    {
        Recorder::quiet(function () use ($event): void {
            $sql = (string) $event->sql;

            if (self::touchesWatchTables($sql)) {
                return;
            }

            self::$count++;

            $watchConnection = config('watch.storage.connection');

            if ($watchConnection !== null && $watchConnection === $event->connectionName) {
                return;
            }

            app(Recorder::class)->record(new Entry(
                type: Entry::TYPE_QUERY,
                name: self::normalize($sql),
                durationMs: $event->time !== null ? (float) $event->time : null,
                payload: [
                    'connection' => (string) $event->connectionName,
                    'sql' => substr($sql, 0, 2000),
                ],
            ));
        });
    }

    private static function touchesWatchTables(string $sql): bool
    {
        return preg_match(self::WATCH_TABLES, $sql) === 1;
    }

    private static function normalize(string $sql): string
    {
        $sql = preg_replace('/\bIN\s*\(\s*\?(?:\s*,\s*\?)+\s*\)/i', 'IN (...)', $sql) ?? $sql;
        $sql = preg_replace('/\s+/', ' ', trim($sql)) ?? $sql;

        return substr($sql, 0, 255);
    }
}
