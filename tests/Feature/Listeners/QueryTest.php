<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('records queries with raw sql, connection and duration', function () {
    trace();
    DB::select('select ? as a', [1]);
    terminateWatch();

    $row = appQueries()->first();

    expect($row->type)->toBe('query')
        ->and($row->name)->toBe('select ? as a')
        ->and($row->payload['connection'])->toBe('testing')
        ->and($row->payload['sql'])->toBe('select ? as a')
        ->and($row->duration_ms)->toBeFloat()->toBeGreaterThanOrEqual(0.0)
        ->and($row->group_hash)->toBe(sha1('query|select ? as a'));
});

it('normalises whitespace and collapses IN lists', function () {
    trace();
    DB::select("select ? as a\n    where 1   in (?, ?, ?)", [1, 1, 2, 3]);
    terminateWatch();

    $row = appQueries()->first();

    expect($row->name)->toBe('select ? as a where 1 IN (...)')
        ->and($row->payload['sql'])->toContain("\n");
});

it('groups queries that differ only in the size of their IN list', function () {
    trace();
    DB::select('select 1 where 1 in (?, ?)', [1, 2]);
    DB::select('select 1 where 1 in (?, ?, ?, ?, ?)', [1, 2, 3, 4, 5]);
    terminateWatch();

    $rows = appQueries();

    expect($rows)->toHaveCount(2)
        ->and($rows[0]->name)->toBe($rows[1]->name)
        ->and($rows[0]->group_hash)->toBe($rows[1]->group_hash);
});

it('truncates the stored name to 255 chars and the raw sql to 2000', function () {
    trace();
    DB::select('select 1 as a /* '.str_repeat('x', 3000).' */');
    terminateWatch();

    $row = appQueries()->first();

    expect(strlen($row->name))->toBe(255)->and(strlen($row->payload['sql']))->toBe(2000);
});

it('skips queries on the watch storage connection but records the app connection', function () {
    config([
        'database.connections.watchdb' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        'watch.storage.connection' => 'watchdb',
    ]);

    $this->artisan('migrate', [
        '--database' => 'watchdb',
        '--path' => dirname(__DIR__, 3).'/database/migrations',
        '--realpath' => true,
    ])->run();

    rebuildWatch();

    trace();
    DB::select('select 1 as app_query');
    DB::connection('watchdb')->select('select 2 as watch_query');
    terminateWatch();

    $names = watchEvents('query')->pluck('name');

    expect($names)->toContain('select 1 as app_query')
        ->and($names)->not->toContain('select 2 as watch_query')
        ->and($names->filter(fn (string $name) => str_contains($name, 'watch_events')))->toBeEmpty();
});

it('does not record watch\'s own storage queries when storage uses the default connection', function () {
    trace();
    DB::select('select 1 as mine');
    terminateWatch();

    trace();
    terminateWatch();

    $own = watchEvents('query')->filter(fn ($row) => str_contains($row->name, 'watch_events') || str_contains($row->name, 'watch_issues'));

    expect($own)->toHaveCount(0);
});

it('records nothing when watch is disabled', function () {
    config(['watch.enabled' => false]);

    trace();
    DB::select('select 1');
    terminateWatch();

    expect(watchEvents())->toHaveCount(0);
});

it('does not break the host when the watch tables are missing', function () {
    trace();
    Schema::drop('watch_events');

    $result = DB::select('select 5 as five');

    terminateWatch();

    expect($result[0]->five)->toBe(5);
});
