<?php

namespace Kalahroudi\Watch\Ai\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Kalahroudi\Watch\Ai\Triage;
use Kalahroudi\Watch\Recorder\Recorder;
use Kalahroudi\Watch\Storage\Models\Issue;

final class TriageIssue implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public function __construct(public readonly int $issueNumber) {}

    public function handle(Triage $triage): void
    {
        $issue = Recorder::withoutRecording(
            fn (): ?Issue => Issue::query()->where('number', $this->issueNumber)->first()
        );

        if ($issue === null) {
            return;
        }

        $triage->analyse($issue);
    }
}
