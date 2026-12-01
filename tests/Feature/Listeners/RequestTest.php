<?php

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Kalahroudi\Watch\Listeners\RecordQuery;
use Kalahroudi\Watch\Tests\Support\TestUser;

it('records a request row named after the route pattern, not the concrete URL', function () {
    Route::get('/users/{id}', fn (string $id) => 'user '.$id)->name('users.show');

    trace();
    $this->get('/users/42?page=2')->assertOk();

    $row = watchEvents('request')->first();

    expect($row)->not->toBeNull()
        ->and($row->name)->toStartWith('GET ')->toEndWith('users/{id}')->not->toContain('42')
        ->and($row->status)->toBe('200')
        ->and($row->payload['route_name'])->toBe('users.show')
        ->and($row->payload['url'])->toEndWith('/users/42')
        ->and($row->payload['ip'])->toBe('127.0.0.1')
        ->and($row->payload['peak_memory'])->toBeInt()->toBeGreaterThan(0)
        ->and($row->payload['action'])->toBe('Closure')
        ->and($row->group_hash)->toBe(sha1('request|'.$row->name))
        ->and($row->server)->toBe('test-server');
});

it('BUG: names the request "METHOD /uri" as documented in docs/PLAN.md and config/watch.php', function () {
    Route::post('/checkout', fn () => 'ok');

    trace();
    $this->post('/checkout')->assertOk();

    expect(watchEvents('request')->first()->name)->toBe('POST /checkout');
});

it('records the response status code', function (string $method, int $status) {
    Route::match([$method], '/status', fn () => response('x', $status));

    trace();
    $this->call($method, '/status');

    expect(watchEvents('request')->first()->status)->toBe((string) $status);
})->with([
    ['GET', 201],
    ['GET', 302],
    ['POST', 422],
    ['DELETE', 500],
]);

it('names unmatched routes "unmatched" and records the 404', function () {
    trace();
    $this->get('/definitely/not/here')->assertNotFound();

    $row = watchEvents('request')->first();

    expect($row->name)->toBe('GET unmatched')->and($row->status)->toBe('404');
});

it('measures the request duration', function () {
    Route::get('/slow', function () {
        usleep(30_000);

        return 'ok';
    });

    trace();
    $this->get('/slow');

    expect(watchEvents('request')->first()->duration_ms)->toBeGreaterThanOrEqual(25.0);
});

it('counts the queries of the request in the payload', function () {
    Route::get('/counted', function () {
        DB::select('select 1');
        DB::select('select 2');
        DB::select('select 3');

        return 'ok';
    });

    trace();
    $this->get('/counted');

    expect(watchEvents('request')->first()->payload['query_count'])->toBe(3);
});

it('BUG: does not leak the query count of watch\'s own storage queries into the next request', function () {
    Route::get('/one', function () {
        DB::select('select 1');

        return 'ok';
    });

    trace();
    $this->get('/one');
    trace();
    $this->get('/one');

    $second = watchEvents('request')->last();

    expect($second->payload['query_count'])->toBe(1);
});

it('shares one trace id across the request, its queries, cache and log entries', function () {
    config(['watch.log_level' => 'info']);

    Route::get('/traced', function () {
        DB::select('select 1');
        Cache::get('some-key');
        logger()->warning('hello from the request');

        return 'ok';
    });

    $traceId = trace();
    $this->get('/traced');

    $rows = watchEvents()->filter(fn ($row) => $row->trace_id === $traceId);
    $types = $rows->pluck('type')->unique()->values()->all();

    expect($types)->toContain('request', 'query', 'cache', 'log')
        ->and($rows->firstWhere('type', 'request')->offset_ms)->toBe(0.0);
});

it('stamps start offsets: later entries have a larger offset than the root', function () {
    Route::get('/offsets', function () {
        usleep(20_000);
        DB::select('select 1 as late');

        return 'ok';
    });

    trace();
    $this->get('/offsets');

    $query = appQueries()->firstWhere('name', 'select 1 as late');
    $request = watchEvents('request')->first();

    expect($request->offset_ms)->toBe(0.0)
        ->and($query->offset_ms)->toBeGreaterThanOrEqual(19.0)
        ->and($query->offset_ms + $query->duration_ms)->toBeLessThanOrEqual($request->duration_ms + 5);
});

it('stamps the authenticated user id on the entries of the request', function () {
    Route::get('/me', function () {
        DB::select('select 1');

        return 'ok';
    });

    trace();
    $this->actingAs(new TestUser(['id' => 7]))->get('/me');

    expect(watchEvents('request')->first()->user_id)->toBe('7')
        ->and(appQueries()->first()->user_id)->toBe('7');
});

it('leaves user_id null for guests', function () {
    Route::get('/guest', fn () => 'ok');

    trace();
    $this->get('/guest');

    expect(watchEvents('request')->first()->user_id)->toBeNull();
});

describe('ignored paths', function () {
    it('skips configured ignore_paths and their sub paths but not look-alikes', function () {
        config(['watch.ignore_paths' => ['horizon/api']]);

        Route::get('/horizon/api', fn () => 'ok');
        Route::get('/horizon/api/stats', fn () => 'ok');
        Route::get('/horizon/apix', fn () => 'ok');

        foreach (['/horizon/api', '/horizon/api/stats', '/horizon/apix'] as $uri) {
            trace();
            $this->get($uri);
        }

        expect(watchEvents('request')->pluck('name')->all())->toHaveCount(1)
            ->and(watchEvents('request')->first()->payload['url'])->toEndWith('/horizon/apix');
    });

    it('ignores the watch dashboard path itself but not /watchlist', function () {
        Route::get('/watchlist', fn () => 'user route');

        foreach (['/watch', '/watch/issues/1', '/watch/ai', '/watchlist'] as $uri) {
            trace();
            $this->get($uri);
        }

        $urls = watchEvents('request')->pluck('payload.url')->all();

        expect($urls)->toHaveCount(1)->and($urls[0])->toEndWith('/watchlist');
    });

    it('follows a custom watch.path', function () {
        config(['watch.path' => 'monitor']);

        Route::get('/monitor/x', fn () => 'dashboard');
        Route::get('/watch/regular', fn () => 'now a regular route');

        foreach (['/monitor/x', '/watch/regular'] as $uri) {
            trace();
            $this->get($uri);
        }

        $urls = watchEvents('request')->pluck('payload.url')->all();

        expect($urls)->toHaveCount(1)->and($urls[0])->toEndWith('/watch/regular');
    });

    it('records nothing at all for an ignored request, not even its queries', function () {
        Route::get('/watch/data', function () {
            DB::select('select 41 as ignored_marker');

            return 'ok';
        });

        trace();
        $this->get('/watch/data');
        terminateWatch();

        expect(appQueries()->where('name', 'select 41 as ignored_marker'))->toHaveCount(0);
    });
});
