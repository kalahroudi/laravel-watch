<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Kalahroudi\Watch\Facades\Watch;
use Kalahroudi\Watch\Recorder\Entry;
use Kalahroudi\Watch\Tests\Support\Thrower;

it('records nothing, not even exceptions, for requests under the watch path', function () {
    Route::get('/watch/boom', function () {
        DB::select('select 1 as inside_dashboard');

        return Thrower::boom('dashboard failure');
    });

    trace();
    $this->get('/watch/boom');
    terminateWatch();

    expect(watchEvents('exception'))->toHaveCount(0)
        ->and(watchEvents('request'))->toHaveCount(0)
        ->and(appQueries()->where('name', 'select 1 as inside_dashboard'))->toHaveCount(0);
});

it('still records exceptions on look-alike paths such as /watchlist', function () {
    Route::get('/watchlist/boom', fn () => Thrower::boom('user route failure'));

    trace();
    $this->get('/watchlist/boom');
    terminateWatch();

    expect(watchEvents('exception')->first()?->payload['message'])->toBe('user route failure');
});

it('resets the suppression after the dashboard request so the next request is recorded', function () {
    Route::get('/watch/page', fn () => 'dashboard');
    Route::get('/normal', fn () => 'ok');

    trace();
    $this->get('/watch/page');
    trace();
    $this->get('/normal');

    expect(watchEvents('request')->pluck('payload.url')->all())->toHaveCount(1);
});

it('keeps the host app working when a filter throws during a real request', function () {
    Watch::filter(fn (Entry $entry) => throw new RuntimeException('filter exploded'));

    Route::get('/fine', function () {
        DB::select('select 1');

        return 'still fine';
    });

    trace();
    $this->get('/fine')->assertOk()->assertSee('still fine');
    terminateWatch();

    expect(watchEvents())->toHaveCount(0);
});

it('keeps the host app working when the ingester throws during a real request', function () {
    app()->singleton(\Kalahroudi\Watch\Ingest\Ingester::class, fn () => new \Kalahroudi\Watch\Tests\Support\ThrowingIngester);
    app()->forgetInstance(\Kalahroudi\Watch\Recorder\Recorder::class);

    Route::get('/fine', fn () => 'still fine');

    trace();
    $this->get('/fine')->assertOk()->assertSee('still fine');
    terminateWatch();

    expect(watchEvents())->toHaveCount(0);
});

it('records nothing for a real request when watch.enabled is false', function () {
    config(['watch.enabled' => false]);

    Route::get('/quiet', function () {
        DB::select('select 1');

        throw new RuntimeException('not recorded');
    });

    trace();
    $this->get('/quiet')->assertStatus(500);
    terminateWatch();

    expect(watchEvents())->toHaveCount(0);
});

it('keeps recording exceptions but drops everything else for an unsampled real request', function () {
    config(['watch.sampling.requests' => 0.0]);
    rebuildWatch();

    Route::get('/sampled-out', function () {
        DB::select('select 1');

        throw new RuntimeException('still recorded');
    });

    trace();
    $this->get('/sampled-out')->assertStatus(500);
    terminateWatch();

    expect(watchEvents()->pluck('type')->unique()->values()->all())->toBe(['exception']);
});

it('stops recording once the per-trace entry cap is hit and stores the dropped count', function () {
    config(['watch.max_entries_per_trace' => 5]);
    rebuildWatch();

    Route::get('/chatty', function () {
        foreach (range(1, 20) as $i) {
            DB::select('select ? as n', [$i]);
        }

        return 'ok';
    });

    trace();
    $this->get('/chatty');
    terminateWatch();

    $rows = watchEvents();

    expect($rows)->toHaveCount(5)
        ->and($rows->first()->payload['dropped'])->toBeGreaterThanOrEqual(15);
});
