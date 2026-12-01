<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Schema;
use Kalahroudi\Watch\Ingest\DirectIngester;
use Kalahroudi\Watch\Ingest\Ingester;
use Kalahroudi\Watch\Ingest\SpoolIngester;
use Kalahroudi\Watch\Recorder\Entry;
use Kalahroudi\Watch\Recorder\Recorder;
use Kalahroudi\Watch\Recorder\Redactor;
use Kalahroudi\Watch\Recorder\Sampler;
use Kalahroudi\Watch\Storage\Models\Event;
use Kalahroudi\Watch\Storage\Models\Issue;
use Kalahroudi\Watch\Tests\TestCase;

pest()->extend(TestCase::class)->in('Feature', 'Unit');

function nowMs(): int
{
    return (int) round(microtime(true) * 1000);
}

/**
 * Drop the singletons that capture config at construction so config changes
 * made inside a test take effect (sampling, redact keys, ingest driver, ...).
 */
function rebuildWatch(): void
{
    foreach ([Sampler::class, Redactor::class, Ingester::class, DirectIngester::class, SpoolIngester::class, Recorder::class] as $abstract) {
        app()->forgetInstance($abstract);
    }
}

/**
 * Open the request trace the provider opens on a real (non-console) boot.
 * Test runs are "running in console", so the provider deliberately skips it,
 * and every HTTP call in a test terminates the app (which clears the traces).
 */
function trace(): string
{
    return app(Recorder::class)->start('request')->id;
}

/** Simulates the app terminating callback (flushes the buffer, closes traces). */
function terminateWatch(): void
{
    app(Recorder::class)->terminate();
}

/**
 * Make the console kernel re-route Symfony command events to Laravel ones, as
 * it does outside of unit-test runs.
 */
function rerouteCommandEvents(): void
{
    app(Kernel::class)->rerouteSymfonyCommandEvents();
}

/**
 * @return Collection<int, Event>
 */
function watchEvents(?string $type = null): Collection
{
    return Event::query()
        ->when($type !== null, fn ($query) => $query->where('type', $type))
        ->orderBy('id')
        ->get();
}

/**
 * Query entries produced by the host app (not Watch's own storage queries).
 *
 * @return Collection<int, Event>
 */
function appQueries(): Collection
{
    return watchEvents('query')->reject(fn (Event $event): bool => str_contains($event->name, 'watch_events') || str_contains($event->name, 'watch_issues'))->values();
}

function seedEvent(array $attributes = []): Event
{
    $row = array_merge([
        'trace_id' => null,
        'type' => 'request',
        'name' => 'GET /',
        'group_hash' => sha1('request|GET /'),
        'status' => '200',
        'duration_ms' => 10.0,
        'offset_ms' => 0.0,
        'user_id' => null,
        'server' => 'test-server',
        'deploy' => null,
        'payload' => [],
        'occurred_at' => nowMs(),
    ], $attributes);

    $row['payload'] = json_encode($row['payload']);

    Event::query()->insert($row);

    return Event::query()->latest('id')->first();
}

/** Bulk insert $count rows sharing the given attributes. */
function seedEvents(int $count, array $attributes = []): void
{
    $rows = [];

    for ($i = 0; $i < $count; $i++) {
        $row = array_merge([
            'trace_id' => null,
            'type' => 'request',
            'name' => 'GET /',
            'group_hash' => sha1('request|GET /'),
            'status' => '200',
            'duration_ms' => 10.0,
            'offset_ms' => 0.0,
            'user_id' => null,
            'server' => 'test-server',
            'deploy' => null,
            'payload' => [],
            'occurred_at' => nowMs(),
        ], $attributes);

        $row['payload'] = json_encode($row['payload']);
        $rows[] = $row;
    }

    foreach (array_chunk($rows, 200) as $chunk) {
        Event::query()->insert($chunk);
    }
}

function makeIssue(array $attributes = []): Issue
{
    static $number = 0;
    $number++;

    return Issue::query()->create(array_merge([
        'number' => $number,
        'type' => 'exception',
        'fingerprint' => sha1('issue-'.$number.'-'.uniqid('', true)),
        'title' => 'Something broke',
        'status' => 'open',
        'priority' => 'medium',
        'first_seen_at' => nowMs(),
        'last_seen_at' => nowMs(),
        'occurrences' => 1,
        'users' => 0,
    ], $attributes));
}

function entry(string $type, string $name, array $attributes = []): Entry
{
    return new Entry(...array_merge([
        'type' => $type,
        'name' => $name,
        'traceId' => '01TESTTRACE000000000000000',
        'server' => 'test-server',
        'occurredAt' => nowMs(),
    ], $attributes));
}

/** Create the `jobs` table and switch the default queue to the database driver. */
function useDatabaseQueue(): void
{
    config([
        'queue.default' => 'database',
        'queue.connections.database' => ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 90],
        'queue.failed.driver' => 'null',
    ]);

    Schema::create('jobs', function ($table): void {
        $table->bigIncrements('id');
        $table->string('queue')->index();
        $table->longText('payload');
        $table->unsignedTinyInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    });

    rebuildWatch();
}

/**
 * @param  array<string, float>  $rates
 * @param  list<string>  $keys
 * @return array{0: Recorder, 1: \Kalahroudi\Watch\Tests\Support\SpyIngester}
 */
function makeRecorder(int $max = 500, array $rates = [], array $keys = ['password', 'token', 'authorization']): array
{
    $spy = new \Kalahroudi\Watch\Tests\Support\SpyIngester;

    return [new Recorder(new Sampler($rates), new Redactor($keys), $spy, $max), $spy];
}
