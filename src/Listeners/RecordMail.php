<?php

namespace Kalahroudi\Watch\Listeners;

use Illuminate\Mail\Events\MessageSent;
use Kalahroudi\Watch\Recorder\Entry;
use Kalahroudi\Watch\Recorder\Recorder;
use Symfony\Component\Mime\Email;

final class RecordMail
{
    public function handle(MessageSent $event): void
    {
        Recorder::quiet(function () use ($event): void {
            $mailable = $event->data['__laravel_mailable'] ?? null;

            $original = $event->sent->getOriginalMessage();

            $subject = $original instanceof Email ? $original->getSubject() : null;
            $to = $original instanceof Email ? $original->getTo() : [];

            $name = is_string($mailable) && $mailable !== ''
                ? $mailable
                : ($subject ?? 'mail');

            app(Recorder::class)->record(new Entry(
                type: Entry::TYPE_MAIL,
                name: substr($name, 0, 255),
                status: 'sent',
                payload: [
                    'to_count' => count($to),
                    'subject' => $subject !== null ? substr($subject, 0, 255) : null,
                ],
            ));
        });
    }
}
