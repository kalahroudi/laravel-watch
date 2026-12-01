<?php

namespace Kalahroudi\Watch\Listeners;

use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Events\NotificationSent;
use Kalahroudi\Watch\Recorder\Entry;
use Kalahroudi\Watch\Recorder\Recorder;

final class RecordNotification
{
    public function handle(object $event): void
    {
        Recorder::quiet(function () use ($event): void {
            if (! $event instanceof NotificationSent && ! $event instanceof NotificationFailed) {
                return;
            }

            $name = is_object($event->notification) ? get_class($event->notification) : 'notification';

            app(Recorder::class)->record(new Entry(
                type: Entry::TYPE_NOTIFICATION,
                name: substr($name, 0, 255),
                status: $event instanceof NotificationSent ? 'sent' : 'failed',
                payload: [
                    'channel' => (string) $event->channel,
                    'notifiable' => is_object($event->notifiable) ? get_class($event->notifiable) : (string) $event->notifiable,
                ],
            ));
        });
    }
}
