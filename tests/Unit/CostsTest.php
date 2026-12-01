<?php

use Kalahroudi\Watch\Ai\Costs;

beforeEach(function () {
    config(['watch.ai.prices' => [
        'gpt-test' => ['input' => 2.0, 'output' => 10.0],
        '*' => ['input' => 1.0, 'output' => 4.0],
    ]]);
});

it('prices tokens per million for the given model', function () {
    expect(Costs::usd('gpt-test', 1_000_000, 1_000_000))->toBe(12.0)
        ->and(Costs::usd('gpt-test', 1000, 500))->toBe(0.007)
        ->and(Costs::usd('gpt-test', 500_000, 0))->toBe(1.0)
        ->and(Costs::usd('gpt-test', 0, 250_000))->toBe(2.5);
});

it("falls back to the '*' price for unknown models", function () {
    expect(Costs::usd('some-other-model', 1_000_000, 1_000_000))->toBe(5.0);
});

it("uses the '*' price when the model is null", function () {
    expect(Costs::usd(null, 2_000_000, 1_000_000))->toBe(6.0);
});

it('is zero without prices or fallback', function () {
    config(['watch.ai.prices' => ['gpt-test' => ['input' => 2.0, 'output' => 10.0]]]);

    expect(Costs::usd('unknown', 1000, 1000))->toBe(0.0)
        ->and(Costs::usd(null, 1000, 1000))->toBe(0.0);

    config(['watch.ai.prices' => []]);

    expect(Costs::usd('gpt-test', 1000, 1000))->toBe(0.0);
});

it('tolerates partially configured prices', function () {
    config(['watch.ai.prices' => ['m' => ['input' => 3.0]]]);

    expect(Costs::usd('m', 1_000_000, 1_000_000))->toBe(3.0);
});

it('rounds to six decimals', function () {
    config(['watch.ai.prices' => ['m' => ['input' => 0.15, 'output' => 0.6]]]);

    expect(Costs::usd('m', 1, 1))->toBe(1.0E-6)
        ->and(Costs::usd('m', 12_345, 6_789))->toBe(round(12_345 / 1e6 * 0.15 + 6_789 / 1e6 * 0.6, 6));
});

it('is zero for zero tokens', function () {
    expect(Costs::usd('gpt-test', 0, 0))->toBe(0.0);
});
