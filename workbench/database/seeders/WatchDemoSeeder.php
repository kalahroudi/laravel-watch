<?php

namespace Workbench\Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Str;
use Kalahroudi\Watch\Ingest\Pipeline;
use Kalahroudi\Watch\Recorder\Entry;
use Kalahroudi\Watch\Storage\Models\Event;
use Kalahroudi\Watch\Storage\Models\Issue;
use Kalahroudi\Watch\Storage\Models\IssueComment;
use Kalahroudi\Watch\Storage\Models\Insight;
use RuntimeException;

class WatchDemoSeeder extends Seeder
{
    /**
     * USD per 1M tokens, mirroring config('watch.ai.prices').
     */
    private const PRICES = [
        'claude-sonnet-5-5' => ['input' => 3.0, 'output' => 15.0],
        'claude-haiku-5-5' => ['input' => 0.8, 'output' => 4.0],
    ];

    private const QUERIES = [
        'select * from "users" where "id" = ? limit 1',
        'select * from "products" where "featured" = ? order by "created_at" desc limit 12',
        'select * from "orders" where "user_id" = ? order by "created_at" desc limit 10',
        'select * from "carts" where "session_id" = ? limit 1',
        'select * from "sessions" where "id" = ? limit 1',
        'select "id", "name" from "addresses" where "user_id" = ?',
        'insert into "orders" ("reference", "user_id", "total") values (?, ?, ?)',
        'update "carts" set "total" = ? where "id" = ?',
        'select count(*) as aggregate from "orders" where "status" = ?',
    ];

    private const N_PLUS_ONE_QUERY = 'select * from "order_items" where "order_id" = ? limit 1';

    private const SLOW_QUERY = 'select * from "report_rows" where "generated_at" >= ? order by "created_at" desc';

    private int $nowMs = 0;

    /** @var list<Entry> */
    private array $buffer = [];

    /**
     * Generate roughly two days of realistic traffic so every dashboard
     * page, issue type and AI panel has data to show.
     */
    public function run(): void
    {
        mt_srand(20261201);

        $this->nowMs = (int) round(microtime(true) * 1000);

        $this->requests();
        $this->jobs();
        $this->commands();
        $this->scheduledTasks();
        $this->aiCalls();

        $this->flush();

        $this->comments();
        $this->digest();

        $count = Event::query()->count();

        if ($count === 0) {
            throw new RuntimeException('WatchDemoSeeder produced no events.');
        }

        $this->command?->info("Seeded {$count} watch events.");
    }

    private function requests(): void
    {
        $routes = ['GET /', 'GET /dashboard', 'GET /products', 'GET /api/products', 'GET /products/{id}', 'GET /orders', 'PATCH /orders/{order}', 'POST /webhooks/stripe', 'DELETE /cart/items'];

        for ($i = 0; $i < 1500; $i++) {
            $this->push($this->requestTrace($routes[array_rand($routes)], $this->hoursAgo()));
        }

        for ($i = 0; $i < 420; $i++) {
            $this->push($this->requestTrace('POST /checkout', $this->hoursAgo()));
        }

        $this->flush();
    }

    /**
     * @return list<Entry>
     */
    private function requestTrace(string $route, int $hoursAgo): array
    {
        $startMs = $this->timeMs($hoursAgo);
        $traceId = $this->traceId();
        $deploy = $hoursAgo < 20 ? 'a91f3c2' : 'f00dfee';
        $server = 'web-'.mt_rand(1, 3);
        $userId = mt_rand(1, 100) <= 85 ? (string) mt_rand(1001, 1024) : null;

        [$min, $max, $errorRate, $notFoundRate] = match (true) {
            $route === 'POST /checkout' => $hoursAgo < 20 ? [1900, 3400, 0.05, 0.0] : [1100, 1900, 0.01, 0.0],
            $route === 'PATCH /orders/{order}' => [280, 1300, 0.005, 0.0],
            $route === 'GET /dashboard' => [150, 1200, 0.002, 0.0],
            $route === 'GET /products/{id}' => [90, 380, 0.0, 0.06],
            default => [60, 520, 0.002, 0.0],
        };

        $totalMs = mt_rand($min, $max);
        $status = $this->statusFor($totalMs, $errorRate, $notFoundRate);

        $entries = [];

        $entries[] = $this->entry(Entry::TYPE_REQUEST, $route, (string) $status, $totalMs, [
            'route_name' => null,
            'action' => 'App\Http\Controllers\\'.str_replace(' ', '', ucwords(strtolower($route), '/ {}')).'Controller',
            'ip' => mt_rand(2, 220).'.'.mt_rand(0, 255).'.'.mt_rand(0, 255).'.'.mt_rand(1, 254),
            'url' => 'https://acme.shop'.str_replace('{id}', (string) mt_rand(1, 9999), str_replace('{order}', (string) mt_rand(1, 9999), explode(' ', $route, 2)[1] ?? '/')),
            'peak_memory' => mt_rand(8, 96) * 1048576,
            'query_count' => 0,
        ], $traceId, 0.0, $startMs, $userId, $server, $deploy);

        $offset = mt_rand(4, 24);
        $queryCount = 0;

        if ($route === 'POST /checkout' && mt_rand(1, 100) <= 70) {
            $repeats = mt_rand(14, 46);

            foreach (range(1, $repeats) as $i) {
                $duration = mt_rand(2, 28);
                $entries[] = $this->entry(Entry::TYPE_QUERY, self::N_PLUS_ONE_QUERY, null, (float) $duration, [
                    'connection' => 'mysql',
                    'sql' => 'select * from `order_items` where `order_id` = '.mt_rand(100, 9000).' limit 1',
                ], $traceId, $offset, $startMs + (int) $offset, $userId, $server, $deploy);
                $offset += $duration + mt_rand(1, 14);
                $queryCount++;
            }
        }

        if ($route === 'GET /dashboard' && mt_rand(1, 100) <= 14) {
            $duration = (float) mt_rand(1100, 2400);
            $entries[] = $this->entry(Entry::TYPE_QUERY, self::SLOW_QUERY, null, $duration, [
                'connection' => 'mysql',
                'sql' => 'select * from `report_rows` where `generated_at` >= \'2026-11-01\' order by `created_at` desc',
            ], $traceId, $offset, $startMs + (int) $offset, $userId, $server, $deploy);
            $offset += (int) $duration;
            $queryCount++;
        }

        $remaining = max(0, $totalMs - $offset - 40);

        for ($i = 0; $i < mt_rand(2, 6) && $offset < $totalMs - 30; $i++) {
            $query = self::QUERIES[array_rand(self::QUERIES)];
            $duration = (float) mt_rand(1, max(2, (int) min(120, $remaining / 4)));
            $entries[] = $this->entry(Entry::TYPE_QUERY, $query, null, $duration, [
                'connection' => 'mysql',
                'sql' => str_replace('?', (string) mt_rand(1, 9999), $query),
            ], $traceId, $offset, $startMs + (int) $offset, $userId, $server, $deploy);
            $offset += (int) $duration + mt_rand(1, 10);
            $queryCount++;
        }

        foreach (range(1, mt_rand(1, 4)) as $i) {
            if ($offset >= $totalMs - 10) {
                break;
            }

            $hit = mt_rand(1, 100) <= 65;

            $entries[] = $this->entry(Entry::TYPE_CACHE, $this->cacheKey(), $hit ? 'hit' : 'miss', (float) mt_rand(1, 9), [
                'store' => 'redis',
            ], $traceId, $offset, $startMs + $offset, $userId, $server, $deploy);

            $offset += mt_rand(1, 6);
        }

        if ($route === 'POST /checkout' || $route === 'PATCH /orders/{order}') {
            $outDuration = (float) mt_rand(120, 620);
            $entries[] = $this->entry(Entry::TYPE_OUTGOING_REQUEST, 'POST api.stripe.com/v1/payment_intents', mt_rand(1, 12) === 1 ? '429' : '200', $outDuration, [
                'url' => 'https://api.stripe.com/v1/payment_intents',
            ], $traceId, $offset, $startMs + $offset, $userId, $server, $deploy);
            $offset += (int) $outDuration;
        }

        if ($route === 'POST /checkout' && $status === 200) {
            $entries[] = $this->entry(Entry::TYPE_MAIL, 'App\Mail\OrderConfirmation', 'sent', null, [
                'to_count' => 1,
                'subject' => 'Your order ORD-'.mt_rand(10000, 99999),
            ], $traceId, $offset, $startMs + $offset, $userId, $server, $deploy);

            $entries[] = $this->entry(Entry::TYPE_NOTIFICATION, 'App\Notifications\OrderShipped', 'sent', null, [
                'channel' => 'mail',
                'notifiable_type' => 'App\Models\User',
            ], $traceId, $offset, $startMs + $offset, $userId, $server, $deploy);

            $entries[] = $this->entry(Entry::TYPE_JOB, 'App\Jobs\SendOrderReceipt', 'queued', null, [
                'queue' => 'emails',
                'connection' => 'redis',
                'attempt' => 1,
                'job_id' => $this->jobId(),
                'delay' => null,
            ], $traceId, $offset, $startMs + $offset, $userId, $server, $deploy);
        }

        if (mt_rand(1, 100) <= 30) {
            [$level, $message] = match (mt_rand(1, 100)) {
                1, 2 => ['error', 'Payment retry scheduled for order ORD-'.mt_rand(10000, 99999)],
                3, 4, 5 => ['warning', 'Fraud score '.(mt_rand(30, 80) / 100).' for order draft'],
                default => ['info', 'Checkout started for cart '.substr(md5((string) mt_rand()), 0, 8).'…'],
            };

            $entries[] = $this->entry(Entry::TYPE_LOG, $message, $level, null, [
                'context' => [],
            ], $traceId, $offset, $startMs + $offset, $userId, $server, $deploy);
        }

        if ($status === 404) {
            $entries[] = $this->entry(Entry::TYPE_EXCEPTION, 'Illuminate\Database\Eloquent\ModelNotFoundException', 'handled', null, $this->exceptionPayload(
                'No query results for model [App\Models\Product] '.mt_rand(9000, 9999).'.',
                'app/Http/Controllers/ProductController.php',
                31,
                'App\Http\Controllers\ProductController',
                'show',
            ), $traceId, $offset, $startMs + $offset, $userId, $server, $deploy);
        }

        if ($status === 500) {
            $entries[] = $this->entry(Entry::TYPE_EXCEPTION, 'Illuminate\Database\QueryException', 'unhandled', null, $this->exceptionPayload(
                "SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'ORD-".mt_rand(10000, 99999)."' for key 'orders.reference'",
                'app/Actions/CreateOrder.php',
                42,
                'App\Actions\CreateOrder',
                'handle',
            ), $traceId, $offset, $startMs + $offset, $userId, $server, $deploy);
        }

        foreach ($entries as $entry) {
            if ($entry->type === Entry::TYPE_REQUEST) {
                $entry = $entry->with(['payload' => [...$entry->payload, 'query_count' => $queryCount]]);
            }

            $this->buffer[] = $entry;
        }

        return [];
    }

    private function jobs(): void
    {
        $plans = [
            ['App\Jobs\SendOrderReceipt', 'emails', 0.02],
            ['App\Jobs\SyncInventoryJob', 'inventory', 0.14],
            ['App\Jobs\RefreshRecommendations', 'default', 0.01],
            ['App\Jobs\GenerateDigest', 'ai', 0.02],
        ];

        for ($i = 0; $i < 560; $i++) {
            [$class, $queue, $failRate] = $plans[array_rand($plans)];

            $hoursAgo = $this->hoursAgo();
            $startMs = $this->timeMs($hoursAgo);
            $traceId = $this->traceId();
            $deploy = $hoursAgo < 20 ? 'a91f3c2' : 'f00dfee';
            $roll = mt_rand(1, 10000) / 10000;

            $duration = (float) mt_rand(80, $class === 'App\Jobs\SyncInventoryJob' ? 2600 : 900);

            $payload = [
                'queue' => $queue,
                'connection' => 'redis',
                'attempt' => 1,
                'job_id' => $this->jobId(),
            ];

            if ($roll < $failRate) {
                $payload['attempt'] = 3;
                $payload['exception'] = 'Illuminate\Http\Client\RequestException';
                $payload['message'] = $class === 'App\Jobs\SyncInventoryJob'
                    ? 'Stripe 429 Too Many Requests'
                    : 'Job failed after 3 attempts';

                $this->push([$this->entry(Entry::TYPE_JOB, $class, 'failed', $duration, $payload, $traceId, 0.0, $startMs, null, 'worker-1', $deploy)]);
            } elseif ($roll < $failRate + 0.02) {
                $payload['attempt'] = 1;
                $payload['exception'] = 'Illuminate\Http\Client\RequestException';
                $payload['message'] = 'Stripe 429 Too Many Requests';

                $this->push([$this->entry(Entry::TYPE_JOB, $class, 'released', $duration, $payload, $traceId, 0.0, $startMs, null, 'worker-1', $deploy)]);
            } else {
                $this->push([$this->entry(Entry::TYPE_JOB, $class, 'processed', $duration, $payload, $traceId, 0.0, $startMs, null, 'worker-1', $deploy)]);
            }
        }

        $this->flush();
    }

    private function commands(): void
    {
        $commands = [
            ['reports:daily', 0, [3000, 9000]],
            ['inventory:sync', 1, [2000, 15000]],
            ['horizon:snapshot', 0, [80, 300]],
            ['watch:prune', 0, [40, 200]],
        ];

        for ($i = 0; $i < 40; $i++) {
            [$name, $failureRate, [$min, $max]] = $commands[array_rand($commands)];

            $hoursAgo = $this->hoursAgo();
            $startMs = $this->timeMs($hoursAgo);

            $this->push([$this->entry(Entry::TYPE_COMMAND, $name, (string) (mt_rand(1, 100) <= $failureRate ? 1 : 0), (float) mt_rand($min, $max), [
                'exit_code' => 0,
                'command' => $name,
            ], $this->traceId(), 0.0, $startMs, null, 'worker-1', $hoursAgo < 20 ? 'a91f3c2' : 'f00dfee')]);
        }

        $this->flush();
    }

    private function scheduledTasks(): void
    {
        $tasks = [
            ['reports:daily', '0 6 * * *', 0.0],
            ['inventory:sync', '*/5 * * * *', 0.1],
            ['horizon:snapshot', '*/5 * * * *', 0.0],
            ['watch:prune', '0 3 * * *', 0.0],
        ];

        for ($i = 0; $i < 120; $i++) {
            [$name, $cron, $failureRate] = $tasks[array_rand($tasks)];

            $hoursAgo = $this->hoursAgo();
            $roll = mt_rand(1, 10000) / 10000;

            $this->push([$this->entry(Entry::TYPE_SCHEDULED_TASK, $name, $roll < $failureRate ? 'failed' : 'ok', (float) mt_rand(30, 4000), [
                'cron' => $cron,
            ], $this->traceId(), 0.0, $this->timeMs($hoursAgo), null, 'worker-1', $hoursAgo < 20 ? 'a91f3c2' : 'f00dfee')]);
        }

        $this->flush();
    }

    private function aiCalls(): void
    {
        $agents = [
            ['App\Ai\Agents\SupportReplyAgent', 'claude-sonnet-5-5', 0.01],
            ['App\Ai\Agents\FraudCheckAgent', 'claude-haiku-5-5', 0.05],
            ['Kalahroudi\Watch\Ai\Agents\DigestAgent', 'claude-haiku-5-5', 0.0],
        ];

        for ($i = 0; $i < 220; $i++) {
            [$class, $model, $failRate] = $agents[array_rand($agents)];

            $hoursAgo = $this->hoursAgo();
            $startMs = $this->timeMs($hoursAgo);
            $duration = (float) mt_rand(400, 9000);

            if (mt_rand(1, 10000) / 10000 < $failRate) {
                $this->push([$this->entry(Entry::TYPE_AI, $class, 'failed', $duration, [
                    'exception' => 'Laravel\Ai\Exceptions\RateLimitedException',
                    'message' => 'Rate limited by provider, retry after 30s',
                    'invocation_id' => (string) Str::uuid(),
                ], $this->traceId(), 0.0, $startMs, null, 'web-1', $hoursAgo < 20 ? 'a91f3c2' : 'f00dfee')]);

                continue;
            }

            $input = mt_rand(600, 12000);
            $output = mt_rand(50, 1200);

            $this->push([$this->entry(Entry::TYPE_AI, $class, 'ok', $duration, [
                'provider' => 'anthropic',
                'model' => $model,
                'input_tokens' => $input,
                'output_tokens' => $output,
                'cache_read_input_tokens' => mt_rand(0, $input / 2),
                'reasoning_tokens' => 0,
                'cost_usd' => $this->cost($model, $input, $output),
                'invocation_id' => (string) Str::uuid(),
            ], $this->traceId(), 0.0, $startMs, null, 'web-1', $hoursAgo < 20 ? 'a91f3c2' : 'f00dfee')]);

            if (mt_rand(1, 100) <= 30) {
                $this->push([$this->entry(Entry::TYPE_AI, 'tool:'.self::class, 'ok', (float) mt_rand(2, 40), [
                    'invocation_id' => (string) Str::uuid(),
                    'tool_invocation_id' => (string) Str::uuid(),
                ], $this->traceId(), 0.0, $startMs + mt_rand(10, 2000), null, 'web-1', 'a91f3c2')]);
            }
        }

        $this->flush();
    }

    private function comments(): void
    {
        $checkout = Issue::query()->where('type', 'performance')->orderBy('number')->first();
        $nPlusOne = Issue::query()->where('title', 'like', 'Possible N+1:%')->orderBy('number')->first();
        $exception = Issue::query()->where('type', 'exception')->orderBy('number')->first();

        if ($checkout !== null) {
            IssueComment::create([
                'issue_id' => $checkout->id,
                'author' => 'Sara K.',
                'body' => 'Reproduced locally — happens when two tabs submit checkout at once.',
            ]);

            IssueComment::create([
                'issue_id' => $checkout->id,
                'author' => 'Ali R.',
                'body' => 'Duration regressed right after deploy a91f3c2 shipped. Rolling back fixed it.',
            ]);
        }

        if ($nPlusOne !== null) {
            IssueComment::create([
                'issue_id' => $nPlusOne->id,
                'author' => 'Sara K.',
                'body' => 'Same root cause as the checkout latency — OrderResource now runs one query per item.',
            ]);
        }

        if ($exception !== null) {
            IssueComment::create([
                'issue_id' => $exception->id,
                'author' => 'Ali R.',
                'body' => 'Alert paged on-call at 03:14, mitigation deployed as hotfix 8842.',
            ]);
        }
    }

    private function digest(): void
    {
        Insight::create([
            'kind' => 'digest',
            'title' => 'Health digest (24h)',
            'body' => 'P95 latency on POST /checkout rose 38% after deploy a91f3c2; the cause is an N+1 on order_items (up to 46 queries per request). '
                .'SyncInventoryJob failures doubled — Stripe returns 429 when inventory:sync fans out. Two new exceptions affect a handful of users; '
                .'everything else is steady versus the previous window.',
            'meta' => [
                'window' => '24h',
                'model' => 'claude-haiku-5-5',
                'input_tokens' => 4200,
                'output_tokens' => 180,
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function exceptionPayload(string $message, string $file, int $line, string $class, string $method): array
    {
        return [
            'message' => $message,
            'file' => $file,
            'line' => $line,
            'code' => 0,
            'trace' => [
                ['class' => $class, 'function' => $method, 'file' => $file, 'line' => $line, 'is_app' => true],
                ['class' => 'App\Http\Controllers\CheckoutController', 'function' => 'store', 'file' => 'app/Http/Controllers/CheckoutController.php', 'line' => 31, 'is_app' => true],
                ['class' => 'Illuminate\Routing\ControllerDispatcher', 'function' => 'dispatch', 'file' => 'vendor/laravel/framework/src/Illuminate/Routing/ControllerDispatcher.php', 'line' => 46, 'is_app' => false],
                ['class' => 'Illuminate\Pipeline\Pipeline', 'function' => 'then', 'file' => 'vendor/laravel/framework/src/Illuminate/Pipeline/Pipeline.php', 'line' => 144, 'is_app' => false],
            ],
        ];
    }

    private function statusFor(int $durationMs, float $errorRate, float $notFoundRate): int
    {
        $roll = mt_rand(1, 100000) / 100000;

        if ($roll < $errorRate) {
            return 500;
        }

        if ($roll < $errorRate + $notFoundRate) {
            return 404;
        }

        return $durationMs > 3000 && mt_rand(1, 100) <= 20 ? 499 : 200;
    }

    private function cacheKey(): string
    {
        return [
            'products:featured',
            'cart:'.substr(md5((string) mt_rand()), 0, 8),
            'user:'.mt_rand(1001, 1024).':orders',
            'shipping:rates:EU',
        ][mt_rand(0, 3)];
    }

    private function cost(string $model, int $input, int $output): float
    {
        $price = self::PRICES[$model] ?? ['input' => 1.0, 'output' => 5.0];

        return round($input / 1e6 * $price['input'] + $output / 1e6 * $price['output'], 6);
    }

    /**
     * Events are spread evenly over the last 48 hours so the 1h, 24h and
     * 7d windows all carry sensible data.
     */
    private function hoursAgo(): int
    {
        return mt_rand(0, 47);
    }

    private function timeMs(int $hoursAgo): int
    {
        return $this->nowMs - $hoursAgo * 3_600_000 - mt_rand(0, 3_599_000);
    }

    private function traceId(): string
    {
        return (string) Str::ulid();
    }

    private function jobId(): string
    {
        return substr(bin2hex(random_bytes(12)), 0, 24);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function entry(
        string $type,
        string $name,
        ?string $status,
        ?float $durationMs,
        array $payload,
        string $traceId,
        float $offsetMs,
        int $occurredAt,
        ?string $userId,
        string $server,
        string $deploy,
    ): Entry {
        return new Entry(
            type: $type,
            name: $name,
            status: $status,
            durationMs: $durationMs,
            payload: $payload,
            traceId: $traceId,
            offsetMs: $offsetMs,
            userId: $userId,
            server: $server,
            deploy: $deploy,
            occurredAt: $occurredAt,
        );
    }

    /**
     * @param  list<Entry>  $entries
     */
    private function push(array $entries): void
    {
        foreach ($entries as $entry) {
            $this->buffer[] = $entry;
        }

        if (count($this->buffer) >= 400) {
            $this->flush();
        }
    }

    private function flush(): void
    {
        if ($this->buffer === []) {
            return;
        }

        $entries = $this->buffer;
        $this->buffer = [];

        app(Pipeline::class)->process($entries);
    }
}
