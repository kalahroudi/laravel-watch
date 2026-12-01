<?php

namespace Kalahroudi\Watch\Listeners;

use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Http\Client\Events\ResponseReceived;
use Kalahroudi\Watch\Recorder\Entry;
use Kalahroudi\Watch\Recorder\Recorder;
use Throwable;

final class RecordOutgoingRequest
{
    /** @var array<int, int> hrtime nanos keyed by spl_object_id of the PSR-7 request */
    private static array $started = [];

    public function handle(object $event): void
    {
        Recorder::quiet(function () use ($event): void {
            if ($event instanceof RequestSending) {
                self::$started[spl_object_id($event->request)] = hrtime(true);

                return;
            }

            if (! $event instanceof ResponseReceived && ! $event instanceof ConnectionFailed) {
                return;
            }

            $key = spl_object_id($event->request);
            $startedNanos = self::$started[$key] ?? null;
            unset(self::$started[$key]);

            $url = (string) $event->request->url();
            $name = strtoupper($event->request->method()).' '.(string) (parse_url($url, PHP_URL_HOST) ?? '').(string) (parse_url($url, PHP_URL_PATH) ?? '');

            if ($event instanceof ResponseReceived) {
                app(Recorder::class)->record(new Entry(
                    type: Entry::TYPE_OUTGOING_REQUEST,
                    name: substr($name, 0, 255),
                    status: (string) $event->response->status(),
                    durationMs: $startedNanos !== null ? (hrtime(true) - $startedNanos) / 1e6 : null,
                    payload: [
                        'url' => $url,
                    ],
                ));

                return;
            }

            app(Recorder::class)->record(new Entry(
                type: Entry::TYPE_OUTGOING_REQUEST,
                name: substr($name, 0, 255),
                status: 'failed',
                durationMs: $startedNanos !== null ? (hrtime(true) - $startedNanos) / 1e6 : null,
                payload: [
                    'url' => $url,
                    'message' => $event->exception instanceof Throwable
                        ? substr((string) $event->exception->getMessage(), 0, 2000)
                        : null,
                ],
            ));
        });
    }
}
