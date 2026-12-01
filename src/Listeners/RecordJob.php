<?php

namespace Kalahroudi\Watch\Listeners;

use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Queue\Events\JobReleasedAfterException;
use Kalahroudi\Watch\Recorder\Entry;
use Kalahroudi\Watch\Recorder\Recorder;
use Throwable;

final class RecordJob
{
    public function handle(object $event): void
    {
        Recorder::quiet(function () use ($event): void {
            $recorder = app(Recorder::class);

            if ($event instanceof JobProcessing) {
                $recorder->start('job');

                return;
            }

            if ($event instanceof JobQueued) {
                $recorder->record(new Entry(
                    type: Entry::TYPE_JOB,
                    name: $this->name($event),
                    status: 'queued',
                    payload: [
                        'queue' => (string) $event->queue,
                        'connection' => (string) $event->connectionName,
                        'attempt' => 1,
                        'job_id' => (string) ($event->id ?? ''),
                        'delay' => $event->delay,
                    ],
                ));

                return;
            }

            [$status, $exception] = match (true) {
                $event instanceof JobProcessed => ['processed', null],
                $event instanceof JobFailed => ['failed', $event->exception],
                $event instanceof JobReleasedAfterException => ['released', $event->exception],
                default => [null, null],
            };

            if ($status === null) {
                return;
            }

            $payload = [
                'queue' => (string) $event->job->getQueue(),
                'connection' => (string) $event->connectionName,
                'attempt' => $event->job->attempts(),
                'job_id' => (string) $event->job->getJobId(),
            ];

            if ($exception instanceof Throwable) {
                $payload['exception'] = get_class($exception);
                $payload['message'] = substr((string) $exception->getMessage(), 0, 2000);
            }

            $recorder->record(new Entry(
                type: Entry::TYPE_JOB,
                name: $event->job->resolveName(),
                status: $status,
                durationMs: $recorder->current()?->elapsedMs(),
                payload: $payload,
            ));

            $recorder->end();
            $recorder->flush();
        });
    }

    private function name(JobQueued $event): string
    {
        $payload = $event->payload();

        $name = is_array($payload) ? ($payload['displayName'] ?? null) : null;

        if (is_string($name) && $name !== '') {
            return $name;
        }

        return is_object($event->job) ? get_class($event->job) : 'job';
    }
}
