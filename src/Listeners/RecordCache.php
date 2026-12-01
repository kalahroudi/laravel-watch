<?php

namespace Kalahroudi\Watch\Listeners;

use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Cache\Events\KeyForgotten;
use Illuminate\Cache\Events\KeyWritten;
use Kalahroudi\Watch\Recorder\Entry;
use Kalahroudi\Watch\Recorder\Recorder;

final class RecordCache
{
    public function handle(object $event): void
    {
        Recorder::quiet(function () use ($event): void {
            $status = match (true) {
                $event instanceof CacheHit => 'hit',
                $event instanceof CacheMissed => 'miss',
                $event instanceof KeyWritten => 'write',
                $event instanceof KeyForgotten => 'forget',
                default => null,
            };

            if ($status === null) {
                return;
            }

            app(Recorder::class)->record(new Entry(
                type: Entry::TYPE_CACHE,
                name: (string) $event->key,
                status: $status,
                payload: [
                    'store' => (string) $event->storeName,
                ],
            ));
        });
    }
}
