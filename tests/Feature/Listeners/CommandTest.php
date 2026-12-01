<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;

beforeEach(function () {
    rerouteCommandEvents();

    Artisan::command('app:work {--fail}', function () {
        Cache::get('command-cache-key');

        return $this->option('fail') ? 2 : 0;
    });
});

it('records a command with its exit code in its own trace', function () {
    $this->artisan('app:work')->assertExitCode(0);
    terminateWatch();

    $command = watchEvents('command')->first();
    $cache = watchEvents('cache')->firstWhere('name', 'command-cache-key');

    expect($command)->not->toBeNull()
        ->and($command->name)->toBe('app:work')
        ->and($command->status)->toBe('0')
        ->and($command->duration_ms)->toBeFloat()->toBeGreaterThanOrEqual(0.0)
        ->and($command->offset_ms)->toBe(0.0)
        ->and($command->trace_id)->toHaveLength(26)
        ->and($cache->trace_id)->toBe($command->trace_id);
});

it('records a failing exit code', function () {
    $this->artisan('app:work', ['--fail' => true])->assertExitCode(2);
    terminateWatch();

    expect(watchEvents('command')->first()->status)->toBe('2');
});

it('gives every command run its own trace', function () {
    $this->artisan('app:work')->run();
    $this->artisan('app:work')->run();
    terminateWatch();

    $commands = watchEvents('command');

    expect($commands)->toHaveCount(2)->and($commands->pluck('trace_id')->unique())->toHaveCount(2);
});

it('ignores watch\'s own commands', function () {
    $this->artisan('watch:prune')->run();
    terminateWatch();

    expect(watchEvents('command'))->toHaveCount(0);
});

it('ignores commands listed in watch.ignore_commands', function () {
    config(['watch.ignore_commands' => ['app:work']]);

    $this->artisan('app:work')->run();
    terminateWatch();

    expect(watchEvents('command'))->toHaveCount(0)
        ->and(watchEvents('cache')->where('name', 'command-cache-key'))->toHaveCount(1);
});

it('respects command sampling', function () {
    config(['watch.sampling.commands' => 0.0]);
    rebuildWatch();

    $this->artisan('app:work')->run();
    terminateWatch();

    expect(watchEvents('command'))->toHaveCount(0)->and(watchEvents('cache'))->toHaveCount(0);
});


it('BUG: flushes the buffer when the command finishes (spec: CommandFinished = record + flush)', function () {
    $this->artisan('app:work')->assertExitCode(0);

    expect(watchEvents('command'))->toHaveCount(1);
});
