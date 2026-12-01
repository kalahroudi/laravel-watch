<?php

use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Kalahroudi\Watch\Ai\Jobs\TriageIssue;
use Kalahroudi\Watch\Ingest\Pipeline;
use Kalahroudi\Watch\Issues\Events\IssueOpened;
use Kalahroudi\Watch\Issues\Events\IssueRegressed;
use Kalahroudi\Watch\Issues\Notifications\IssueAlert;
use Kalahroudi\Watch\Storage\Models\Issue;

function boomEntry(int $line = 10): \Kalahroudi\Watch\Recorder\Entry
{
    return entry('exception', RuntimeException::class, [
        'status' => 'unhandled',
        'payload' => ['message' => 'boom', 'file' => '/app/Foo.php', 'line' => $line],
    ]);
}

beforeEach(function () {
    config(['watch.broadcast' => false, 'watch.alerts.notifiable' => 'ops@example.com']);
});

it('sends the IssueAlert notification to the configured mail address for a new issue', function () {
    Notification::fake();

    app(Pipeline::class)->process([boomEntry()]);

    Notification::assertSentOnDemand(IssueAlert::class, function (IssueAlert $notification, array $channels, AnonymousNotifiable $notifiable) {
        return $notification->issue->number === 1
            && $channels === ['mail']
            && $notifiable->routes['mail'] === 'ops@example.com';
    });
    Notification::assertSentOnDemandTimes(IssueAlert::class, 1);
});

it('sends only once per fingerprint within the throttle window', function () {
    Notification::fake();

    app(Pipeline::class)->process([boomEntry()]);
    Issue::query()->update(['status' => 'resolved']);
    app(Pipeline::class)->process([boomEntry()]);

    Notification::assertSentOnDemandTimes(IssueAlert::class, 1);
});

it('alerts again for a regression once the throttle window is over', function () {
    Notification::fake();

    app(Pipeline::class)->process([boomEntry()]);
    Cache::forget('watch:alerts:'.sha1(Issue::query()->first()->fingerprint));
    Issue::query()->update(['status' => 'resolved']);
    app(Pipeline::class)->process([boomEntry()]);

    Notification::assertSentOnDemandTimes(IssueAlert::class, 2);
    Notification::assertSentOnDemand(IssueAlert::class, fn (IssueAlert $notification) => $notification->issue->status === 'open' && $notification->issue->occurrences === 2);
});

it('throttles per fingerprint, not globally', function () {
    Notification::fake();

    app(Pipeline::class)->process([boomEntry(1), boomEntry(2)]);

    Notification::assertSentOnDemandTimes(IssueAlert::class, 2);
});

it('BUG: throttle_minutes = 0 disables throttling instead of suppressing every alert', function () {
    config(['watch.alerts.throttle_minutes' => 0]);
    Notification::fake();

    app(Pipeline::class)->process([boomEntry()]);

    Notification::assertSentOnDemandTimes(IssueAlert::class, 1);
});

it('sends nothing without a configured notifiable', function () {
    config(['watch.alerts.notifiable' => null]);
    Notification::fake();

    app(Pipeline::class)->process([boomEntry()]);

    Notification::assertNothingSent();
});

it('does not alert for repeat occurrences of an open issue', function () {
    Notification::fake();

    app(Pipeline::class)->process([boomEntry()]);
    app(Pipeline::class)->process([boomEntry()]);
    app(Pipeline::class)->process([boomEntry()]);

    Notification::assertSentOnDemandTimes(IssueAlert::class, 1);
});

it('alerts for every issue type', function () {
    Notification::fake();

    app(Pipeline::class)->process([
        entry('request', 'GET /slow', ['durationMs' => 5000.0]),
        entry('job', 'App\\Jobs\\X', ['status' => 'failed']),
    ]);

    Notification::assertSentOnDemandTimes(IssueAlert::class, 2);
});

it('also sends mail through the real mail channel without throwing', function () {
    app(Pipeline::class)->process([boomEntry()]);

    expect(Issue::query()->count())->toBe(1);
});

it('builds the mail, database and array representations', function () {
    app(Pipeline::class)->process([boomEntry()]);

    $issue = Issue::query()->first();
    $notification = new IssueAlert($issue);
    $notifiable = new AnonymousNotifiable;

    $mail = $notification->toMail($notifiable);

    expect($mail->subject)->toBe('[Watch] WATCH-1: RuntimeException: boom')
        ->and($mail->actionUrl)->toEndWith('/watch/issues/1')
        ->and($notification->toDatabase($notifiable))->toMatchArray([
            'issue_number' => 1,
            'display_number' => 'WATCH-1',
            'type' => 'exception',
            'priority' => 'high',
            'status' => 'open',
            'occurrences' => 1,
        ])
        ->and($notification->toArray($notifiable))->toBe($notification->toDatabase($notifiable));
});

it('routes anonymous notifiables only to the channels they were given', function () {
    $notification = new IssueAlert(makeIssue());

    $notifiable = (new AnonymousNotifiable)->route('mail', 'a@b.c');

    expect($notification->via($notifiable))->toBe(['mail'])
        ->and($notification->via(new stdClass))->toContain('mail', 'database');
});

it('uses the configured issue prefix', function () {
    config(['watch.issue_prefix' => 'ACME']);
    Notification::fake();

    app(Pipeline::class)->process([boomEntry()]);

    Notification::assertSentOnDemand(IssueAlert::class, fn (IssueAlert $notification) => $notification->issue->displayNumber() === 'ACME-1');
});

describe('auto triage', function () {
    it('dispatches TriageIssue for a new issue when ai.auto_triage is on', function () {
        config(['watch.ai.auto_triage' => true]);
        Queue::fake();

        app(Pipeline::class)->process([boomEntry()]);

        Queue::assertPushed(TriageIssue::class, fn (TriageIssue $job) => $job->issueNumber === 1);
        Queue::assertPushed(TriageIssue::class, 1);
    });

    it('does not dispatch when auto_triage is off', function () {
        config(['watch.ai.auto_triage' => false]);
        Queue::fake();

        app(Pipeline::class)->process([boomEntry()]);

        Queue::assertNotPushed(TriageIssue::class);
    });

    it('dispatches even when the alert itself is throttled (once per IssueOpened/IssueRegressed)', function () {
        config(['watch.ai.auto_triage' => true]);
        Queue::fake();

        app(Pipeline::class)->process([boomEntry()]);
        Issue::query()->update(['status' => 'resolved']);
        app(Pipeline::class)->process([boomEntry()]);

        Queue::assertPushed(TriageIssue::class, 2);
    });

    it('triages on regression events as well', function () {
        config(['watch.ai.auto_triage' => true]);
        Queue::fake();

        $issue = makeIssue(['number' => 41]);
        event(new IssueRegressed($issue));

        Queue::assertPushed(TriageIssue::class, fn (TriageIssue $job) => $job->issueNumber === 41);
    });

    it('records no watch events for the alerting itself', function () {
        config(['watch.ai.auto_triage' => true]);
        Queue::fake();
        Notification::fake();

        event(new IssueOpened(makeIssue()));

        expect(watchEvents())->toHaveCount(0);
    });
});
