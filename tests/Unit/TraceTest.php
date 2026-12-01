<?php

use Kalahroudi\Watch\Recorder\Trace;

it('generates 26 char ULID trace ids that are unique', function () {
    $a = Trace::start('request');
    $b = Trace::start('request');

    expect($a->id)->toHaveLength(26)->and($a->id)->not->toBe($b->id);
});

it('is sampled by default and measures elapsed milliseconds', function () {
    $trace = Trace::start('job');

    usleep(5_000);

    expect($trace->sampled)->toBeTrue()
        ->and($trace->type)->toBe('job')
        ->and($trace->elapsedMs())->toBeGreaterThanOrEqual(4.5);
});

it('can be started unsampled', function () {
    expect(Trace::start('request', false)->sampled)->toBeFalse();
});
