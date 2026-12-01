<?php

namespace Kalahroudi\Watch\Listeners;

use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Kalahroudi\Watch\Recorder\Entry;
use Kalahroudi\Watch\Recorder\Recorder;

final class RecordScheduledTask
{
    public function handle(object $event): void
    {
        Recorder::quiet(function () use ($event): void {
            $recorder = app(Recorder::class);

            if ($event instanceof ScheduledTaskStarting) {
                $recorder->start('schedule');

                return;
            }

            [$status, $durationMs] = match (true) {
                $event instanceof ScheduledTaskFinished => ['ok', $event->runtime * 1000],
                $event instanceof ScheduledTaskFailed => ['failed', null],
                $event instanceof ScheduledTaskSkipped => ['skipped', null],
                default => [null, null],
            };

            if ($status === null) {
                return;
            }

            $task = $event->task;

            $recorder->record(new Entry(
                type: Entry::TYPE_SCHEDULED_TASK,
                name: $this->name($task),
                status: $status,
                durationMs: $durationMs,
                payload: [
                    'cron' => (string) ($task->expression ?? ''),
                ],
            ));

            $recorder->end();
            $recorder->flush();
        });
    }

    private function name(object $task): string
    {
        $name = ($task->description ?? null)
            ?: ($task->command ?? 'task');

        return substr((string) $name, 0, 255);
    }
}
