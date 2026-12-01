<?php

use Kalahroudi\Watch\Ai\Ai;

it('is enabled by default when laravel/ai is installed', function () {
    expect(Ai::enabled())->toBeTrue();
});

it('is disabled through config', function () {
    config(['watch.ai.enabled' => false]);

    expect(Ai::enabled())->toBeFalse();
});
