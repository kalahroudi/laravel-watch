<?php

namespace Kalahroudi\Watch\Storage;

use Kalahroudi\Watch\Storage\Models\Event;
use Kalahroudi\Watch\Storage\Models\Issue;

final class Metrics
{
    private const ROW_CAP = 5000;

    public const WINDOWS = ['1h', '24h', '7d', '30d'];

    public static function windowMs(string $window): int
    {
        return match ($window) {
            '1h' => 3_600_000,
            '7d' => 7 * 86_400_000,
            '30d' => 30 * 86_400_000,
            default => 86_400_000,
        };
    }

    /**
     * Event count per type within the window, for the side navigation.
     *
     * @return array<string, int>
     */
    public function typeCounts(string $window): array
    {
        return Event::query()
            ->where('occurred_at', '>=', $this->now() - self::windowMs($window))
            ->groupBy('type')
            ->selectRaw('type, count(*) as aggregate')
            ->pluck('aggregate', 'type')
            ->map(fn ($count): int => (int) $count)
            ->all();
    }

    /**
     * Total number of open issues.
     */
    public function openIssues(): int
    {
        return Issue::query()->where('status', 'open')->count();
    }

    /**
     * Aggregate health summary for a window, each metric carrying the
     * value, the previous-window value and the delta.
     */
    public function summary(string $window): array
    {
        $windowMs = self::windowMs($window);
        $now = $this->now();

        $current = $this->stats($now - $windowMs, $now);
        $previous = $this->stats($now - 2 * $windowMs, $now - $windowMs);

        return [
            'window' => $window,
            'requests' => $this->compare($current['requests'], $previous['requests']),
            'request_p95_ms' => $this->compare($current['request_p95_ms'], $previous['request_p95_ms']),
            'exceptions_handled' => $this->compare($current['exceptions_handled'], $previous['exceptions_handled']),
            'exceptions_unhandled' => $this->compare($current['exceptions_unhandled'], $previous['exceptions_unhandled']),
            'job_attempts' => $this->compare($current['job_attempts'], $previous['job_attempts']),
            'job_failure_pct' => $this->compare($current['job_failure_pct'], $previous['job_failure_pct']),
            'users_impacted' => $this->compare($current['users_impacted'], $previous['users_impacted']),
        ];
    }

    /**
     * Request counts per bucket of the window, split by status class:
     * ok (2xx/3xx), warn (4xx) and error (5xx).
     *
     * @return list<array{t: int, ok: int, warn: int, error: int}>
     */
    public function requestSeries(string $window, int $buckets = 48): array
    {
        $windowMs = self::windowMs($window);
        $bucketMs = max(1, intdiv($windowMs, max(1, $buckets)));
        $start = $this->now() - $windowMs;

        $rows = Event::query()
            ->where('type', 'request')
            ->where('occurred_at', '>=', $start)
            ->orderByDesc('occurred_at')
            ->limit(self::ROW_CAP)
            ->get(['occurred_at', 'status']);

        $series = [];

        for ($i = 0; $i < $buckets; $i++) {
            $series[$i] = ['t' => $start + $i * $bucketMs, 'ok' => 0, 'warn' => 0, 'error' => 0];
        }

        foreach ($rows as $row) {
            $index = intdiv(max(0, (int) $row->occurred_at - $start), $bucketMs);
            $index = min($buckets - 1, max(0, $index));

            $status = (string) $row->status;

            $key = match (true) {
                str_starts_with($status, '4') => 'warn',
                str_starts_with($status, '5') => 'error',
                default => 'ok',
            };

            $series[$index][$key]++;
        }

        return array_values($series);
    }

    /**
     * Routes that exceeded their latency threshold within the window.
     *
     * @return list<array<string, mixed>>
     */
    public function routesOverThreshold(string $window): array
    {
        $start = $this->now() - self::windowMs($window);

        $rows = Event::query()
            ->where('type', 'request')
            ->where('occurred_at', '>=', $start)
            ->orderByDesc('occurred_at')
            ->limit(self::ROW_CAP)
            ->get(['name', 'status', 'duration_ms']);

        $defaultThreshold = (int) config('watch.thresholds.request', 1000);
        $thresholds = (array) config('watch.thresholds.routes', []);

        $routes = [];

        foreach ($rows as $row) {
            $threshold = (int) ($thresholds[$row->name] ?? $defaultThreshold);

            $route = $routes[$row->name] ??= [
                'name' => $row->name,
                'threshold_ms' => $threshold,
                'count' => 0,
                'over_threshold' => 0,
                'max_ms' => 0.0,
                'durations' => [],
            ];

            $route['count']++;

            if ($row->duration_ms !== null) {
                $route['durations'][] = (float) $row->duration_ms;
                $route['max_ms'] = max($route['max_ms'], (float) $row->duration_ms);

                if ($row->duration_ms >= $threshold) {
                    $route['over_threshold']++;
                }
            }

            $routes[$row->name] = $route;
        }

        return collect($routes)
            ->filter(fn (array $route): bool => $route['over_threshold'] > 0)
            ->map(fn (array $route): array => [
                'name' => $route['name'],
                'threshold_ms' => $route['threshold_ms'],
                'count' => $route['count'],
                'over_threshold' => $route['over_threshold'],
                'max_ms' => round($route['max_ms'], 2),
                'p95_ms' => self::p95($route['durations']),
            ])
            ->sortByDesc('over_threshold')
            ->take(50)
            ->values()
            ->all();
    }

    /**
     * Grouped stats for one event type: count, avg, p95, max, failure rate.
     *
     * @return list<array<string, mixed>>
     */
    public function groups(string $type, string $window): array
    {
        $start = $this->now() - self::windowMs($window);

        $rows = Event::query()
            ->where('type', $type)
            ->where('occurred_at', '>=', $start)
            ->orderByDesc('occurred_at')
            ->limit(self::ROW_CAP)
            ->get(['name', 'type', 'status', 'duration_ms']);

        $groups = [];

        foreach ($rows as $row) {
            $group = $groups[$row->name] ??= [
                'name' => $row->name,
                'count' => 0,
                'failures' => 0,
                'durations' => [],
            ];

            $group['count']++;

            if ($row->duration_ms !== null) {
                $group['durations'][] = (float) $row->duration_ms;
            }

            if (self::isFailure($row->type, $row->status)) {
                $group['failures']++;
            }

            $groups[$row->name] = $group;
        }

        return collect($groups)
            ->map(fn (array $group): array => [
                'name' => $group['name'],
                'count' => $group['count'],
                'avg_ms' => $group['durations'] === [] ? null : round(array_sum($group['durations']) / count($group['durations']), 2),
                'p95_ms' => self::p95($group['durations']),
                'max_ms' => $group['durations'] === [] ? null : round(max($group['durations']), 2),
                'failure_pct' => $group['count'] === 0 ? 0.0 : round($group['failures'] / $group['count'] * 100, 1),
            ])
            ->sortByDesc('count')
            ->take(200)
            ->values()
            ->all();
    }

    /**
     * Processed vs failed per queue within the window.
     *
     * @return list<array<string, mixed>>
     */
    public function queues(string $window): array
    {
        $start = $this->now() - self::windowMs($window);

        $rows = Event::query()
            ->where('type', 'job')
            ->where('occurred_at', '>=', $start)
            ->orderByDesc('occurred_at')
            ->limit(self::ROW_CAP)
            ->get(['status', 'payload']);

        $queues = [];

        foreach ($rows as $row) {
            $queue = (string) ($row->payload['queue'] ?? 'default');

            $entry = $queues[$queue] ??= ['queue' => $queue, 'processed' => 0, 'failed' => 0, 'released' => 0, 'queued' => 0];

            $entry[match ((string) $row->status) {
                'processed' => 'processed',
                'failed' => 'failed',
                'released' => 'released',
                'queued' => 'queued',
                default => 'processed',
            }]++;

            $queues[$queue] = $entry;
        }

        return collect($queues)->sortByDesc('processed')->take(50)->values()->all();
    }

    /**
     * Scheduled tasks within the window with their last run and status.
     *
     * @return list<array<string, mixed>>
     */
    public function scheduledTasks(string $window): array
    {
        $start = $this->now() - self::windowMs($window);

        $rows = Event::query()
            ->where('type', 'scheduled_task')
            ->where('occurred_at', '>=', $start)
            ->orderByDesc('occurred_at')
            ->limit(self::ROW_CAP)
            ->get(['name', 'status', 'occurred_at']);

        $tasks = [];

        foreach ($rows as $row) {
            $task = $tasks[$row->name] ??= [
                'name' => $row->name,
                'count' => 0,
                'failures' => 0,
                'last_run_at' => null,
                'last_status' => null,
            ];

            $task['count']++;

            if ($row->status === 'failed') {
                $task['failures']++;
            }

            if ($task['last_run_at'] === null || $row->occurred_at > $task['last_run_at']) {
                $task['last_run_at'] = $row->occurred_at;
                $task['last_status'] = $row->status;
            }

            $tasks[$row->name] = $task;
        }

        return collect($tasks)->sortByDesc('last_run_at')->take(100)->values()->all();
    }

    /**
     * AI usage per agent and model: calls, tokens, p95 duration, cost, errors.
     *
     * @return list<array<string, mixed>>
     */
    public function aiUsage(string $window): array
    {
        $start = $this->now() - self::windowMs($window);

        $rows = Event::query()
            ->where('type', 'ai')
            ->where('occurred_at', '>=', $start)
            ->orderByDesc('occurred_at')
            ->limit(self::ROW_CAP)
            ->get(['name', 'status', 'duration_ms', 'payload']);

        $agents = [];

        foreach ($rows as $row) {
            if (str_starts_with($row->name, 'tool:') || str_starts_with($row->name, 'embeddings:')) {
                continue;
            }

            $model = (string) ($row->payload['model'] ?? 'unknown');
            $key = $row->name.'|'.$model;

            $agent = $agents[$key] ??= [
                'agent' => $row->name,
                'model' => $model,
                'calls' => 0,
                'errors' => 0,
                'input_tokens' => 0,
                'output_tokens' => 0,
                'cost_usd' => 0.0,
                'durations' => [],
            ];

            $agent['calls']++;

            if ($row->status === 'failed') {
                $agent['errors']++;
            }

            $agent['input_tokens'] += (int) ($row->payload['input_tokens'] ?? 0);
            $agent['output_tokens'] += (int) ($row->payload['output_tokens'] ?? 0);
            $agent['cost_usd'] += (float) ($row->payload['cost_usd'] ?? 0);

            if ($row->duration_ms !== null) {
                $agent['durations'][] = (float) $row->duration_ms;
            }

            $agents[$key] = $agent;
        }

        return collect($agents)
            ->map(fn (array $agent): array => [
                'agent' => $agent['agent'],
                'model' => $agent['model'],
                'calls' => $agent['calls'],
                'errors' => $agent['errors'],
                'input_tokens' => $agent['input_tokens'],
                'output_tokens' => $agent['output_tokens'],
                'cost_usd' => round($agent['cost_usd'], 6),
                'p95_ms' => self::p95($agent['durations']),
            ])
            ->sortByDesc('calls')
            ->take(100)
            ->values()
            ->all();
    }

    /**
     * Daily AI spend for the last N days, oldest first.
     *
     * @return list<array{date: string, cost_usd: float}>
     */
    public function aiDailySpend(int $days = 14): array
    {
        $dayMs = 86_400_000;
        $start = $this->now() - ($days - 1) * $dayMs;

        $rows = Event::query()
            ->where('type', 'ai')
            ->where('occurred_at', '>=', $start)
            ->orderByDesc('occurred_at')
            ->limit(self::ROW_CAP)
            ->get(['occurred_at', 'payload']);

        $spend = [];

        for ($i = 0; $i < $days; $i++) {
            $bucket = intdiv($start + $i * $dayMs, $dayMs);
            $spend[$bucket] = ['date' => date('Y-m-d', (int) ($bucket * $dayMs / 1000)), 'cost_usd' => 0.0];
        }

        foreach ($rows as $row) {
            $bucket = intdiv((int) $row->occurred_at, $dayMs);

            if (! isset($spend[$bucket])) {
                continue;
            }

            $spend[$bucket]['cost_usd'] += (float) ($row->payload['cost_usd'] ?? 0);
        }

        return array_values(array_map(
            fn (array $day): array => ['date' => $day['date'], 'cost_usd' => round($day['cost_usd'], 6)],
            $spend,
        ));
    }

    /**
     * Nearest-rank 95th percentile computed in PHP to stay portable.
     *
     * @param  list<float|int>  $durations
     */
    public static function p95(array $durations): ?float
    {
        if ($durations === []) {
            return null;
        }

        $durations = array_values($durations);
        sort($durations);

        $index = max(0, (int) ceil(0.95 * count($durations)) - 1);

        return round((float) $durations[$index], 2);
    }

    public static function isFailure(?string $type, ?string $status): bool
    {
        if ($status === null) {
            return false;
        }

        return match ($type) {
            'request' => str_starts_with($status, '4') || str_starts_with($status, '5'),
            'job' => in_array($status, ['failed', 'released'], true),
            'exception' => $status === 'unhandled',
            default => $status === 'failed',
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function stats(int $start, int $end): array
    {
        $jobRows = Event::query()
            ->where('type', 'job')
            ->where('status', '!=', 'queued')
            ->where('occurred_at', '>=', $start)
            ->where('occurred_at', '<', $end)
            ->count('id');

        $failedJobs = Event::query()
            ->where('type', 'job')
            ->where('status', 'failed')
            ->where('occurred_at', '>=', $start)
            ->where('occurred_at', '<', $end)
            ->count('id');

        return [
            'requests' => $this->count('request', $start, $end),
            'request_p95_ms' => self::p95($this->durations('request', $start, $end)),
            'exceptions_handled' => Event::query()
                ->where('type', 'exception')
                ->where('status', 'handled')
                ->where('occurred_at', '>=', $start)
                ->where('occurred_at', '<', $end)
                ->count('id'),
            'exceptions_unhandled' => Event::query()
                ->where('type', 'exception')
                ->where('status', 'unhandled')
                ->where('occurred_at', '>=', $start)
                ->where('occurred_at', '<', $end)
                ->count('id'),
            'job_attempts' => $jobRows,
            'job_failure_pct' => $jobRows === 0 ? 0.0 : round($failedJobs / $jobRows * 100, 1),
            'users_impacted' => Event::query()
                ->where('occurred_at', '>=', $start)
                ->where('occurred_at', '<', $end)
                ->whereNotNull('user_id')
                ->where(function ($query): void {
                    $query
                        ->where(function ($query): void {
                            $query->where('type', 'request')->where('status', 'like', '5%');
                        })
                        ->orWhere('type', 'exception');
                })
                ->distinct()
                ->count('user_id'),
        ];
    }

    private function count(string $type, int $start, int $end): int
    {
        return Event::query()
            ->where('type', $type)
            ->where('occurred_at', '>=', $start)
            ->where('occurred_at', '<', $end)
            ->count('id');
    }

    /**
     * @return list<float>
     */
    private function durations(string $type, int $start, int $end): array
    {
        return Event::query()
            ->where('type', $type)
            ->where('occurred_at', '>=', $start)
            ->where('occurred_at', '<', $end)
            ->orderByDesc('occurred_at')
            ->limit(self::ROW_CAP)
            ->pluck('duration_ms')
            ->filter(fn ($duration): bool => $duration !== null)
            ->map(fn ($duration): float => (float) $duration)
            ->values()
            ->all();
    }

    /**
     * @param  float|int|null  $value
     * @param  float|int|null  $previous
     * @return array<string, mixed>
     */
    private function compare(mixed $value, mixed $previous): array
    {
        return [
            'value' => $value,
            'previous' => $previous,
            'delta' => ($value ?? 0) - ($previous ?? 0),
        ];
    }

    private function now(): int
    {
        return (int) round(microtime(true) * 1000);
    }
}
