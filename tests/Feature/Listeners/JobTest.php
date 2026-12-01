<?php

use Illuminate\Support\Facades\Route;
use Kalahroudi\Watch\Storage\Models\Event;
use Kalahroudi\Watch\Tests\Support\FailingJob;
use Kalahroudi\Watch\Tests\Support\RecordingJob;
use Kalahroudi\Watch\Tests\Support\RetryingJob;

function runWorkerOnce(): void
{
    test()->artisan('queue:work', ['--once' => true])->run();
}

describe('sync dispatch inside a request', function () {
    it('keeps the job and its inner entries in the request trace', function () {
        Route::get('/dispatch', function () {
            RecordingJob::dispatch();

            return 'ok';
        });

        $traceId = trace();
        $this->get('/dispatch')->assertOk();

        $job = watchEvents('job')->firstWhere('status', 'processed');
        $cache = watchEvents('cache')->firstWhere('name', 'job-cache-key');
        $request = watchEvents('request')->first();

        expect($job)->not->toBeNull()
            ->and($job->name)->toBe(RecordingJob::class)
            ->and($job->trace_id)->toBe($traceId)
            ->and($job->payload['connection'])->toBe('sync')
            ->and($job->duration_ms)->toBeFloat()
            ->and($job->offset_ms)->toBeGreaterThan(0.0)
            ->and($cache->trace_id)->toBe($traceId)
            ->and($request->trace_id)->toBe($traceId)
            ->and($request->offset_ms)->toBe(0.0)
            ->and(watchEvents()->pluck('trace_id')->filter()->unique())->toHaveCount(1);
    });

    it('still records the request after the nested job trace ended', function () {
        Route::get('/dispatch', function () {
            RecordingJob::dispatch();

            return 'ok';
        });

        trace();
        $this->get('/dispatch');

        expect(watchEvents('request'))->toHaveCount(1);
    });
});

describe('worker-style processing', function () {
    it('records the queued entry in the dispatching trace and the processed entry in its own trace', function () {
        useDatabaseQueue();

        $requestTrace = trace();
        RecordingJob::dispatch();
        terminateWatch();

        runWorkerOnce();
        terminateWatch();

        $queued = watchEvents('job')->firstWhere('status', 'queued');
        $processed = watchEvents('job')->firstWhere('status', 'processed');
        $cache = watchEvents('cache')->firstWhere('name', 'job-cache-key');

        expect($queued->trace_id)->toBe($requestTrace)
            ->and($queued->name)->toBe(RecordingJob::class)
            ->and($queued->payload['connection'])->toBe('database')
            ->and($processed->trace_id)->not->toBe($requestTrace)
            ->and($processed->trace_id)->toHaveLength(26)
            ->and($processed->name)->toBe(RecordingJob::class)
            ->and($processed->offset_ms)->toBe(0.0)
            ->and($processed->duration_ms)->toBeFloat()
            ->and($processed->payload)->toMatchArray(['queue' => 'default', 'connection' => 'database', 'attempt' => 1])
            ->and($processed->payload['job_id'])->not->toBe('')
            ->and($cache->trace_id)->toBe($processed->trace_id);
    });

    it('records a failed job with the exception class and message', function () {
        useDatabaseQueue();

        FailingJob::dispatch();
        terminateWatch();
        runWorkerOnce();
        terminateWatch();

        $failed = watchEvents('job')->firstWhere('status', 'failed');

        expect($failed)->not->toBeNull()
            ->and($failed->name)->toBe(FailingJob::class)
            ->and($failed->payload['exception'])->toBe(RuntimeException::class)
            ->and($failed->payload['message'])->toBe('job went wrong')
            ->and($failed->offset_ms)->toBe(0.0);
    });

    it('records the unhandled exception thrown by the job', function () {
        useDatabaseQueue();

        FailingJob::dispatch();
        terminateWatch();
        runWorkerOnce();
        terminateWatch();

        $exception = watchEvents('exception')->firstWhere('name', RuntimeException::class);

        expect($exception)->not->toBeNull()
            ->and($exception->status)->toBe('unhandled')
            ->and($exception->payload['message'])->toBe('job went wrong');
    });

    it('records a released job when attempts remain', function () {
        useDatabaseQueue();

        RetryingJob::dispatch();
        terminateWatch();
        runWorkerOnce();
        terminateWatch();

        $released = watchEvents('job')->firstWhere('status', 'released');

        expect($released)->not->toBeNull()
            ->and($released->payload['exception'])->toBe(RuntimeException::class)
            ->and($released->payload['message'])->toBe('try again')
            ->and(watchEvents('job')->where('status', 'failed'))->toHaveCount(0);
    });

    it('gives each processed job its own trace', function () {
        useDatabaseQueue();

        RecordingJob::dispatch();
        RecordingJob::dispatch();
        terminateWatch();
        runWorkerOnce();
        runWorkerOnce();
        terminateWatch();

        $processed = watchEvents('job')->where('status', 'processed');

        expect($processed)->toHaveCount(2)
            ->and($processed->pluck('trace_id')->unique())->toHaveCount(2);
    });

    it('BUG: flushes the buffer when the job finishes (spec: record + flush) instead of holding it until the process ends', function () {
        useDatabaseQueue();

        RecordingJob::dispatch();
        terminateWatch();
        Event::query()->delete();

        runWorkerOnce();

        expect(watchEvents('job')->where('status', 'processed'))->toHaveCount(1);
    });

    it('BUG: links the exception thrown by a failed worker job to the job trace', function () {
        useDatabaseQueue();

        FailingJob::dispatch();
        terminateWatch();
        runWorkerOnce();
        terminateWatch();

        $job = watchEvents('job')->firstWhere('status', 'failed');
        $exception = watchEvents('exception')->firstWhere('name', RuntimeException::class);

        expect($exception->trace_id)->toBe($job->trace_id);
    });
});
