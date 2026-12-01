<?php

use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Kalahroudi\Watch\Tests\Support\TestMailable;
use Kalahroudi\Watch\Tests\Support\TestNotification;

it('records a sent mailable named after its class with recipient count and subject', function () {
    trace();
    Mail::to(['a@example.com', 'b@example.com'])->send(new TestMailable);
    terminateWatch();

    $row = watchEvents('mail')->first();

    expect($row)->not->toBeNull()
        ->and($row->name)->toBe(TestMailable::class)
        ->and($row->status)->toBe('sent')
        ->and($row->payload)->toBe(['to_count' => 2, 'subject' => 'Welcome aboard']);
});

it('falls back to the subject for raw mail', function () {
    trace();
    Mail::raw('plain body', fn ($message) => $message->to('a@example.com')->subject('Raw subject'));
    terminateWatch();

    $row = watchEvents('mail')->first();

    expect($row->name)->toBe('Raw subject')->and($row->payload['to_count'])->toBe(1);
});

it('records mail inside the surrounding trace', function () {
    $traceId = trace();
    Mail::to('a@example.com')->send(new TestMailable);
    terminateWatch();

    expect(watchEvents('mail')->first()->trace_id)->toBe($traceId);
});

it('records a sent notification with channel and notifiable type', function () {
    trace();
    Notification::route('mail', 'a@example.com')->notify(new TestNotification);
    terminateWatch();

    $row = watchEvents('notification')->first();

    expect($row)->not->toBeNull()
        ->and($row->name)->toBe(TestNotification::class)
        ->and($row->status)->toBe('sent')
        ->and($row->payload)->toBe(['channel' => 'mail', 'notifiable' => AnonymousNotifiable::class]);
});

it('records a failed notification', function () {
    trace();
    event(new NotificationFailed(new AnonymousNotifiable, new TestNotification, 'slack', ['error' => 'boom']));
    terminateWatch();

    $row = watchEvents('notification')->first();

    expect($row->status)->toBe('failed')->and($row->payload['channel'])->toBe('slack');
});

it('records the mail behind a mail notification as well', function () {
    trace();
    Notification::route('mail', 'a@example.com')->notify(new TestNotification);
    terminateWatch();

    expect(watchEvents('mail'))->toHaveCount(1)->and(watchEvents('notification'))->toHaveCount(1);
});
