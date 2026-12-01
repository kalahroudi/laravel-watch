<?php

namespace Kalahroudi\Watch\Issues;

use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Kalahroudi\Watch\Ai\Jobs\TriageIssue;
use Kalahroudi\Watch\Issues\Events\IssueOpened;
use Kalahroudi\Watch\Issues\Events\IssueRegressed;
use Kalahroudi\Watch\Issues\Notifications\IssueAlert;
use Kalahroudi\Watch\Recorder\Recorder;
use Kalahroudi\Watch\Storage\Models\Issue;

final class SendIssueAlert
{
    public function handle(IssueOpened|IssueRegressed $event): void
    {
        Recorder::quiet(function () use ($event): void {
            Recorder::withoutRecording(function () use ($event): void {
                $issue = $event->issue;

                $this->maybeTriage($issue->number);

                if ($this->throttled($issue->fingerprint)) {
                    return;
                }

                $this->notify($issue);
            });
        });
    }

    private function throttled(string $fingerprint): bool
    {
        $minutes = (int) config('watch.alerts.throttle_minutes', 10);

        // Zero or negative means no throttling at all.
        if ($minutes <= 0) {
            return false;
        }

        return ! Cache::add(
            'watch:alerts:'.sha1($fingerprint),
            true,
            now()->addMinutes($minutes),
        );
    }

    private function notify(Issue $issue): void
    {
        $notification = new IssueAlert($issue);

        foreach ((array) config('watch.alerts.notifiable', []) as $address) {
            if ($address === null || $address === '') {
                continue;
            }

            self::route('mail', $address)->notify($notification);
        }

        foreach ((array) config('watch.alerts.routes', []) as $channel => $target) {
            if (empty($target)) {
                continue;
            }

            if ($channel === 'slack' && ! IssueAlert::slackSupported()) {
                continue;
            }

            self::route($channel, $target)->notify($notification);
        }
    }

    private static function route(string $channel, mixed $target): AnonymousNotifiable
    {
        return Notification::route($channel, $target);
    }

    private function maybeTriage(int $issueNumber): void
    {
        if (! config('watch.ai.auto_triage', false)) {
            return;
        }

        TriageIssue::dispatch($issueNumber);
    }
}
