<?php

namespace Kalahroudi\Watch\Listeners;

use Illuminate\Log\Events\MessageLogged;
use Kalahroudi\Watch\Recorder\Entry;
use Kalahroudi\Watch\Recorder\Recorder;

final class RecordLog
{
    private const LEVELS = [
        'debug' => 100,
        'info' => 200,
        'notice' => 250,
        'warning' => 300,
        'error' => 400,
        'critical' => 500,
        'alert' => 550,
        'emergency' => 600,
    ];

    public function handle(MessageLogged $event): void
    {
        Recorder::quiet(function () use ($event): void {
            $threshold = self::LEVELS[strtolower((string) config('watch.log_level', 'info'))] ?? 200;
            $level = self::LEVELS[strtolower((string) $event->level)] ?? 200;

            if ($level < $threshold) {
                return;
            }

            app(Recorder::class)->record(new Entry(
                type: Entry::TYPE_LOG,
                name: substr((string) $event->message, 0, 255),
                status: (string) $event->level,
                payload: [
                    'context' => $event->context,
                ],
            ));
        });
    }
}
