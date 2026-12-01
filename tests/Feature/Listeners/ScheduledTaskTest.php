<?php

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;

function schedule(): Schedule
{
    return app(Schedule::class);
}

it('records a finished task as ok with its cron expression and runtime', function () {
    schedule()->call(function () {
        Cache::get('scheduled-cache-key');
        usleep(10_000);
    })->name('nightly-report')->everyMinute();

    $this->artisan('schedule:run');
    terminateWatch();

    $task = watchEvents('scheduled_task')->first();
    $cache = watchEvents('cache')->firstWhere('name', 'scheduled-cache-key');

    expect($task)->not->toBeNull()
        ->and($task->name)->toBe('nightly-report')
        ->and($task->status)->toBe('ok')
        ->and($task->payload['cron'])->toBe('* * * * *')
        ->and($task->duration_ms)->toBeGreaterThanOrEqual(9.0)
        ->and($task->offset_ms)->toBe(0.0)
        ->and($cache->trace_id)->toBe($task->trace_id);
});

it('records a failing task as failed', function () {
    schedule()->call(fn () => throw new RuntimeException('schedule boom'))->name('flaky')->everyMinute();

    $this->artisan('schedule:run');
    terminateWatch();

    $task = watchEvents('scheduled_task')->first();

    expect($task->name)->toBe('flaky')->and($task->status)->toBe('failed');
});

it('records a skipped task as skipped', function () {
    schedule()->call(fn () => 1)->name('paused')->everyMinute()->skip(fn () => true);

    $this->artisan('schedule:run');
    terminateWatch();

    expect(watchEvents('scheduled_task')->first()->status)->toBe('skipped');
});

it('names artisan-command tasks after the command line', function () {
    schedule()->exec('true')->everyMinute();

    $this->artisan('schedule:run');
    terminateWatch();

    expect(watchEvents('scheduled_task')->first()->name)->toContain('true');
});

it('records each task in its own trace', function () {
    schedule()->call(fn () => 1)->name('a')->everyMinute();
    schedule()->call(fn () => 1)->name('b')->everyMinute();

    $this->artisan('schedule:run');
    terminateWatch();

    $tasks = watchEvents('scheduled_task');

    expect($tasks->pluck('name')->sort()->values()->all())->toBe(['a', 'b'])
        ->and($tasks->pluck('trace_id')->unique())->toHaveCount(2);
});


it('BUG: flushes the buffer when a scheduled task finishes (a long-running schedule:work would buffer forever)', function () {
    schedule()->call(fn () => 1)->name('flush-me')->everyMinute();

    $this->artisan('schedule:run');

    expect(watchEvents('scheduled_task'))->toHaveCount(1);
});
