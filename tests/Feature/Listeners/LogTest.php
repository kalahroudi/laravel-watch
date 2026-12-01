<?php

use Illuminate\Support\Facades\Log;

it('records messages at or above the configured level', function (string $level, bool $recorded) {
    config(['watch.log_level' => 'warning']);

    trace();
    Log::log($level, 'a '.$level.' message');
    terminateWatch();

    $row = watchEvents('log')->firstWhere('name', 'a '.$level.' message');

    expect($row !== null)->toBe($recorded);

    if ($recorded) {
        expect($row->status)->toBe($level);
    }
})->with([
    ['debug', false],
    ['info', false],
    ['notice', false],
    ['warning', true],
    ['error', true],
    ['critical', true],
    ['alert', true],
    ['emergency', true],
]);

it('defaults to info', function () {
    config(['watch.log_level' => 'info']);

    trace();
    Log::debug('too quiet');
    Log::info('loud enough');
    terminateWatch();

    expect(watchEvents('log')->pluck('name')->all())->toBe(['loud enough']);
});

it('is case-insensitive about the configured level', function () {
    config(['watch.log_level' => 'ERROR']);

    trace();
    Log::warning('below');
    Log::error('at');
    terminateWatch();

    expect(watchEvents('log')->pluck('name')->all())->toBe(['at']);
});

it('stores the redacted context', function () {
    config(['watch.log_level' => 'info']);

    trace();
    Log::info('login', ['user' => 'ann', 'password' => 'hunter2', 'nested' => ['api_key' => 'k', 'ok' => 1]]);
    terminateWatch();

    $context = watchEvents('log')->first()->payload['context'];

    expect($context)->toBe(['user' => 'ann', 'password' => '***', 'nested' => ['api_key' => '***', 'ok' => 1]]);
});

it('truncates long messages to 255 characters', function () {
    config(['watch.log_level' => 'info']);

    trace();
    Log::info(str_repeat('m', 400));
    terminateWatch();

    expect(strlen(watchEvents('log')->first()->name))->toBe(255);
});

it('shares the trace of the surrounding execution', function () {
    config(['watch.log_level' => 'info']);

    $traceId = trace();
    Log::info('in trace');
    terminateWatch();

    expect(watchEvents('log')->first()->trace_id)->toBe($traceId);
});
