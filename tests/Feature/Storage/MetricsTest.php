<?php

use Kalahroudi\Watch\Storage\Metrics;

function metrics(): Metrics
{
    return app(Metrics::class);
}

function minutesAgo(int|float $minutes): int
{
    return nowMs() - (int) ($minutes * 60_000);
}

describe('p95', function () {
    it('uses the nearest-rank method on a known dataset', function () {
        expect(Metrics::p95(range(1, 100)))->toBe(95.0)
            ->and(Metrics::p95(range(1, 20)))->toBe(19.0)
            ->and(Metrics::p95(range(1, 10)))->toBe(10.0)
            ->and(Metrics::p95([5]))->toBe(5.0)
            ->and(Metrics::p95([1, 2]))->toBe(2.0);
    });

    it('does not depend on input order and handles floats', function () {
        expect(Metrics::p95([100, 1, 50, 2, 99, 3]))->toBe(100.0)
            ->and(Metrics::p95([0.123, 0.456]))->toBe(0.46);
    });

    it('is null without data', function () {
        expect(Metrics::p95([]))->toBeNull();
    });

    it('is not skewed by a single outlier below the 95th percentile', function () {
        $durations = array_fill(0, 99, 10.0);
        $durations[] = 10_000.0;

        expect(Metrics::p95($durations))->toBe(10.0);
    });
});

describe('isFailure', function () {
    it('classifies per type', function (?string $type, ?string $status, bool $failure) {
        expect(Metrics::isFailure($type, $status))->toBe($failure);
    })->with([
        ['request', '200', false],
        ['request', '302', false],
        ['request', '404', true],
        ['request', '500', true],
        ['job', 'processed', false],
        ['job', 'queued', false],
        ['job', 'failed', true],
        ['job', 'released', true],
        ['exception', 'handled', false],
        ['exception', 'unhandled', true],
        ['outgoing_request', 'failed', true],
        ['outgoing_request', '200', false],
        ['query', null, false],
    ]);
});

describe('summary', function () {
    it('counts requests in the window and compares with the previous window', function () {
        seedEvents(3, ['type' => 'request', 'occurred_at' => minutesAgo(10)]);
        seedEvents(1, ['type' => 'request', 'occurred_at' => minutesAgo(90)]);
        seedEvents(5, ['type' => 'request', 'occurred_at' => minutesAgo(600)]);

        $summary = metrics()->summary('1h');

        expect($summary['window'])->toBe('1h')
            ->and($summary['requests'])->toBe(['value' => 3, 'previous' => 1, 'delta' => 2])
            ->and(metrics()->summary('24h')['requests'])->toBe(['value' => 9, 'previous' => 0, 'delta' => 9]);
    });

    it('computes the request p95 and its delta', function () {
        foreach (range(1, 20) as $ms) {
            seedEvent(['type' => 'request', 'duration_ms' => (float) $ms, 'occurred_at' => minutesAgo(5)]);
        }

        foreach ([100.0, 200.0] as $ms) {
            seedEvent(['type' => 'request', 'duration_ms' => $ms, 'occurred_at' => minutesAgo(90)]);
        }

        $p95 = metrics()->summary('1h')['request_p95_ms'];

        expect($p95)->toBe(['value' => 19.0, 'previous' => 200.0, 'delta' => 19.0 - 200.0]);
    });

    it('has a null p95 and zero delta without requests', function () {
        expect(metrics()->summary('1h')['request_p95_ms'])->toBe(['value' => null, 'previous' => null, 'delta' => 0]);
    });

    it('splits handled and unhandled exceptions', function () {
        seedEvents(2, ['type' => 'exception', 'name' => 'E', 'status' => 'handled', 'occurred_at' => minutesAgo(5)]);
        seedEvents(3, ['type' => 'exception', 'name' => 'E', 'status' => 'unhandled', 'occurred_at' => minutesAgo(5)]);
        seedEvents(1, ['type' => 'exception', 'name' => 'E', 'status' => 'unhandled', 'occurred_at' => minutesAgo(90)]);

        $summary = metrics()->summary('1h');

        expect($summary['exceptions_handled']['value'])->toBe(2)
            ->and($summary['exceptions_unhandled'])->toBe(['value' => 3, 'previous' => 1, 'delta' => 2]);
    });

    it('computes job attempts (excluding queued) and the failure percentage', function () {
        seedEvents(6, ['type' => 'job', 'name' => 'J', 'status' => 'processed', 'occurred_at' => minutesAgo(5)]);
        seedEvents(2, ['type' => 'job', 'name' => 'J', 'status' => 'failed', 'occurred_at' => minutesAgo(5)]);
        seedEvents(2, ['type' => 'job', 'name' => 'J', 'status' => 'released', 'occurred_at' => minutesAgo(5)]);
        seedEvents(9, ['type' => 'job', 'name' => 'J', 'status' => 'queued', 'occurred_at' => minutesAgo(5)]);

        $summary = metrics()->summary('1h');

        expect($summary['job_attempts']['value'])->toBe(10)
            ->and($summary['job_failure_pct']['value'])->toBe(20.0);
    });

    it('counts distinct users hit by 5xx responses or exceptions', function () {
        seedEvent(['type' => 'request', 'status' => '500', 'user_id' => '1', 'occurred_at' => minutesAgo(5)]);
        seedEvent(['type' => 'request', 'status' => '503', 'user_id' => '1', 'occurred_at' => minutesAgo(5)]);
        seedEvent(['type' => 'request', 'status' => '500', 'user_id' => '2', 'occurred_at' => minutesAgo(5)]);
        seedEvent(['type' => 'request', 'status' => '200', 'user_id' => '3', 'occurred_at' => minutesAgo(5)]);
        seedEvent(['type' => 'request', 'status' => '404', 'user_id' => '4', 'occurred_at' => minutesAgo(5)]);
        seedEvent(['type' => 'exception', 'name' => 'E', 'status' => 'unhandled', 'user_id' => '5', 'occurred_at' => minutesAgo(5)]);
        seedEvent(['type' => 'exception', 'name' => 'E', 'status' => 'unhandled', 'user_id' => null, 'occurred_at' => minutesAgo(5)]);

        expect(metrics()->summary('1h')['users_impacted']['value'])->toBe(3);
    });

    it('maps windows to milliseconds', function () {
        expect(Metrics::windowMs('1h'))->toBe(3_600_000)
            ->and(Metrics::windowMs('24h'))->toBe(86_400_000)
            ->and(Metrics::windowMs('7d'))->toBe(604_800_000)
            ->and(Metrics::windowMs('30d'))->toBe(2_592_000_000)
            ->and(Metrics::windowMs('bogus'))->toBe(86_400_000);
    });
});

describe('requestSeries', function () {
    it('returns the requested number of buckets, oldest first and evenly spaced', function () {
        $series = metrics()->requestSeries('24h');

        expect($series)->toHaveCount(48)
            ->and(metrics()->requestSeries('1h', 12))->toHaveCount(12);

        $deltas = collect($series)->pluck('t')->sliding(2)->map(fn ($pair) => $pair->last() - $pair->first())->unique();

        expect($deltas->all())->toBe([1_800_000])
            ->and($series[0])->toHaveKeys(['t', 'ok', 'warn', 'error']);
    });

    it('buckets requests by time and splits them into status classes', function () {
        seedEvent(['type' => 'request', 'status' => '200', 'occurred_at' => minutesAgo(1)]);
        seedEvent(['type' => 'request', 'status' => '302', 'occurred_at' => minutesAgo(1)]);
        seedEvent(['type' => 'request', 'status' => '404', 'occurred_at' => minutesAgo(1)]);
        seedEvent(['type' => 'request', 'status' => '422', 'occurred_at' => minutesAgo(1)]);
        seedEvent(['type' => 'request', 'status' => '500', 'occurred_at' => minutesAgo(1)]);
        seedEvent(['type' => 'request', 'status' => '200', 'occurred_at' => minutesAgo(58)]);
        seedEvent(['type' => 'request', 'status' => '200', 'occurred_at' => minutesAgo(120)]);
        seedEvent(['type' => 'query', 'status' => null, 'occurred_at' => minutesAgo(1)]);

        $series = collect(metrics()->requestSeries('1h', 12));

        expect($series->sum('ok'))->toBe(3)
            ->and($series->sum('warn'))->toBe(2)
            ->and($series->sum('error'))->toBe(1)
            ->and($series->last())->toMatchArray(['ok' => 2, 'warn' => 2, 'error' => 1])
            ->and($series->first()['ok'])->toBe(1);
    });

    it('is all zeros without data', function () {
        $series = collect(metrics()->requestSeries('7d'));

        expect($series->sum(fn ($bucket) => $bucket['ok'] + $bucket['warn'] + $bucket['error']))->toBe(0);
    });
});

describe('routesOverThreshold', function () {
    it('lists routes with at least one request over their threshold', function () {
        config(['watch.thresholds.request' => 100, 'watch.thresholds.routes' => ['GET /report' => 1000]]);

        foreach ([50.0, 150.0, 300.0] as $ms) {
            seedEvent(['type' => 'request', 'name' => 'GET /slow', 'duration_ms' => $ms]);
        }

        seedEvent(['type' => 'request', 'name' => 'GET /fast', 'duration_ms' => 10.0]);
        seedEvent(['type' => 'request', 'name' => 'GET /report', 'duration_ms' => 500.0]);

        $routes = metrics()->routesOverThreshold('24h');

        expect($routes)->toHaveCount(1)
            ->and($routes[0])->toBe(['name' => 'GET /slow', 'threshold_ms' => 100, 'count' => 3, 'over_threshold' => 2, 'max_ms' => 300.0, 'p95_ms' => 300.0]);
    });

    it('orders by the number of slow hits', function () {
        config(['watch.thresholds.request' => 100]);

        seedEvents(1, ['type' => 'request', 'name' => 'GET /one', 'duration_ms' => 200.0]);
        seedEvents(3, ['type' => 'request', 'name' => 'GET /three', 'duration_ms' => 200.0]);

        expect(collect(metrics()->routesOverThreshold('24h'))->pluck('name')->all())->toBe(['GET /three', 'GET /one']);
    });
});

describe('groups', function () {
    it('aggregates count, avg, p95, max and failure percentage per name', function () {
        foreach ([10, 20, 30, 40] as $ms) {
            seedEvent(['type' => 'request', 'name' => 'GET /a', 'status' => '200', 'duration_ms' => (float) $ms]);
        }

        seedEvent(['type' => 'request', 'name' => 'GET /a', 'status' => '500', 'duration_ms' => 100.0]);
        seedEvent(['type' => 'request', 'name' => 'GET /b', 'status' => '200', 'duration_ms' => 7.0]);
        seedEvent(['type' => 'job', 'name' => 'GET /a', 'status' => 'failed', 'duration_ms' => 1.0]);

        $groups = collect(metrics()->groups('request', '24h'));

        expect($groups->pluck('name')->all())->toBe(['GET /a', 'GET /b'])
            ->and($groups[0])->toBe(['name' => 'GET /a', 'count' => 5, 'avg_ms' => 40.0, 'p95_ms' => 100.0, 'max_ms' => 100.0, 'failure_pct' => 20.0])
            ->and($groups[1])->toBe(['name' => 'GET /b', 'count' => 1, 'avg_ms' => 7.0, 'p95_ms' => 7.0, 'max_ms' => 7.0, 'failure_pct' => 0.0]);
    });

    it('returns null timings for events without durations and respects the window', function () {
        seedEvent(['type' => 'cache', 'name' => 'k', 'status' => 'hit', 'duration_ms' => null]);
        seedEvent(['type' => 'cache', 'name' => 'old', 'status' => 'hit', 'duration_ms' => null, 'occurred_at' => nowMs() - 2 * 86_400_000]);

        $groups = metrics()->groups('cache', '24h');

        expect($groups)->toHaveCount(1)
            ->and($groups[0])->toBe(['name' => 'k', 'count' => 1, 'avg_ms' => null, 'p95_ms' => null, 'max_ms' => null, 'failure_pct' => 0.0]);
    });
});

describe('queues', function () {
    it('counts processed, failed, released and queued per queue', function () {
        seedEvents(3, ['type' => 'job', 'name' => 'J', 'status' => 'processed', 'payload' => ['queue' => 'default']]);
        seedEvents(1, ['type' => 'job', 'name' => 'J', 'status' => 'failed', 'payload' => ['queue' => 'default']]);
        seedEvents(2, ['type' => 'job', 'name' => 'J', 'status' => 'processed', 'payload' => ['queue' => 'emails']]);
        seedEvents(1, ['type' => 'job', 'name' => 'J', 'status' => 'released', 'payload' => ['queue' => 'emails']]);
        seedEvents(4, ['type' => 'job', 'name' => 'J', 'status' => 'queued', 'payload' => ['queue' => 'emails']]);

        $queues = metrics()->queues('24h');

        expect($queues)->toBe([
            ['queue' => 'default', 'processed' => 3, 'failed' => 1, 'released' => 0, 'queued' => 0],
            ['queue' => 'emails', 'processed' => 2, 'failed' => 0, 'released' => 1, 'queued' => 4],
        ]);
    });
});

describe('scheduledTasks', function () {
    it('BUG: reports the last run and status per task (scheduledTasks never writes its counters back)', function () {
        seedEvent(['type' => 'scheduled_task', 'name' => 'report', 'status' => 'ok', 'occurred_at' => minutesAgo(30)]);
        seedEvent(['type' => 'scheduled_task', 'name' => 'report', 'status' => 'failed', 'occurred_at' => minutesAgo(5)]);
        seedEvent(['type' => 'scheduled_task', 'name' => 'cleanup', 'status' => 'ok', 'occurred_at' => minutesAgo(60)]);

        $tasks = collect(metrics()->scheduledTasks('24h'))->keyBy('name');

        expect($tasks['report']['last_status'])->toBe('failed')
            ->and($tasks['report']['count'])->toBe(2)
            ->and($tasks['report']['failures'])->toBe(1)
            ->and($tasks['cleanup']['last_status'])->toBe('ok')
            ->and(collect(metrics()->scheduledTasks('24h'))->pluck('name')->all())->toBe(['report', 'cleanup']);
    });
});

describe('aiUsage', function () {
    it('aggregates calls, errors, tokens, cost and p95 per agent and model, skipping tools and embeddings', function () {
        seedEvent(['type' => 'ai', 'name' => 'App\\Agents\\A', 'status' => 'ok', 'duration_ms' => 100.0, 'payload' => ['model' => 'm1', 'input_tokens' => 1000, 'output_tokens' => 200, 'cost_usd' => 0.01]]);
        seedEvent(['type' => 'ai', 'name' => 'App\\Agents\\A', 'status' => 'ok', 'duration_ms' => 300.0, 'payload' => ['model' => 'm1', 'input_tokens' => 500, 'output_tokens' => 100, 'cost_usd' => 0.005]]);
        seedEvent(['type' => 'ai', 'name' => 'App\\Agents\\A', 'status' => 'failed', 'duration_ms' => 10.0, 'payload' => ['model' => 'm1']]);
        seedEvent(['type' => 'ai', 'name' => 'App\\Agents\\A', 'status' => 'ok', 'duration_ms' => 50.0, 'payload' => ['model' => 'm2', 'input_tokens' => 10, 'output_tokens' => 5, 'cost_usd' => 0.0001]]);
        seedEvent(['type' => 'ai', 'name' => 'tool:X', 'status' => 'ok', 'payload' => []]);
        seedEvent(['type' => 'ai', 'name' => 'embeddings:e', 'status' => 'ok', 'payload' => ['model' => 'e']]);

        $usage = collect(metrics()->aiUsage('24h'))->keyBy(fn ($row) => $row['agent'].'|'.$row['model']);

        expect($usage)->toHaveCount(2)
            ->and($usage['App\\Agents\\A|m1'])->toBe([
                'agent' => 'App\\Agents\\A', 'model' => 'm1', 'calls' => 3, 'errors' => 1,
                'input_tokens' => 1500, 'output_tokens' => 300, 'cost_usd' => 0.015, 'p95_ms' => 300.0,
            ])
            ->and($usage['App\\Agents\\A|m2']['calls'])->toBe(1);
    });
});

describe('aiDailySpend', function () {
    it('BUG: returns one bucket per day ending today, oldest first, summing cost per day (buckets end yesterday)', function () {
        seedEvent(['type' => 'ai', 'name' => 'A', 'payload' => ['cost_usd' => 0.5], 'occurred_at' => nowMs()]);
        seedEvent(['type' => 'ai', 'name' => 'A', 'payload' => ['cost_usd' => 0.25], 'occurred_at' => nowMs()]);
        seedEvent(['type' => 'ai', 'name' => 'tool:X', 'payload' => [], 'occurred_at' => nowMs()]);
        seedEvent(['type' => 'ai', 'name' => 'A', 'payload' => ['cost_usd' => 2.0], 'occurred_at' => nowMs() - 3 * 86_400_000]);
        seedEvent(['type' => 'ai', 'name' => 'A', 'payload' => ['cost_usd' => 99.0], 'occurred_at' => nowMs() - 30 * 86_400_000]);

        $spend = metrics()->aiDailySpend(7);

        expect($spend)->toHaveCount(7)
            ->and(collect($spend)->pluck('date')->all())->toBe(collect($spend)->pluck('date')->sort()->values()->all())
            ->and(collect($spend)->sum('cost_usd'))->toBe(2.75)
            ->and($spend[6]['date'])->toBe(gmdate('Y-m-d'))
            ->and($spend[6]['cost_usd'])->toBe(0.75)
            ->and($spend[3]['cost_usd'])->toBe(2.0);
    });

    it('defaults to 14 days and returns zeros without data', function () {
        $spend = metrics()->aiDailySpend();

        expect($spend)->toHaveCount(14)->and(collect($spend)->sum('cost_usd'))->toBe(0.0);
    });
});
