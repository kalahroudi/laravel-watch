<?php

use Kalahroudi\Watch\Recorder\Sampler;

it('always samples at rate 1.0 and never at 0.0', function () {
    $sampler = new Sampler(['requests' => 1.0, 'commands' => 0.0]);

    foreach (range(1, 50) as $_) {
        expect($sampler->shouldSample('request'))->toBeTrue()
            ->and($sampler->shouldSample('command'))->toBeFalse();
    }
});

it('maps trace types to the configured sampling keys', function () {
    $sampler = new Sampler(['requests' => 0.0, 'jobs' => 1.0, 'commands' => 0.0]);

    expect($sampler->shouldSample('request'))->toBeFalse()
        ->and($sampler->shouldSample('job'))->toBeTrue()
        ->and($sampler->shouldSample('command'))->toBeFalse();
});

it('defaults to sampling when a rate is not configured', function () {
    $sampler = new Sampler([]);

    expect($sampler->shouldSample('request'))->toBeTrue()
        ->and($sampler->shouldSample('schedule'))->toBeTrue();
});

it('samples fractional rates statistically', function () {
    mt_srand(1234);

    $sampler = new Sampler(['requests' => 0.5]);
    $hits = 0;

    foreach (range(1, 2000) as $_) {
        $hits += $sampler->shouldSample('request') ? 1 : 0;
    }

    expect($hits)->toBeGreaterThan(800)->toBeLessThan(1200);
});
