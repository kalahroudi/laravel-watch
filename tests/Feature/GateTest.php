<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Kalahroudi\Watch\Facades\Watch;
use Kalahroudi\Watch\Http\Middleware\Authorize;
use Kalahroudi\Watch\Recorder\Entry;
use Kalahroudi\Watch\Tests\Support\TestUser;

function setEnvironment(string $env): void
{
    app()['env'] = $env;
}

afterEach(function () {
    app()['env'] = 'testing';
});

describe('viewWatch gate', function () {
    it('is defined', function () {
        expect(Gate::has('viewWatch'))->toBeTrue();
    });

    it('allows everyone in the local environment', function () {
        setEnvironment('local');

        expect(Gate::allows('viewWatch'))->toBeTrue()
            ->and(Gate::forUser(new TestUser(['id' => 1]))->allows('viewWatch'))->toBeTrue();
    });

    it('denies in production, with or without a user', function () {
        setEnvironment('production');

        expect(Gate::allows('viewWatch'))->toBeFalse()
            ->and(Gate::forUser(new TestUser(['id' => 1]))->allows('viewWatch'))->toBeFalse();
    });

    it('denies in other non-local environments', function (string $env) {
        setEnvironment($env);

        expect(Gate::allows('viewWatch'))->toBeFalse();
    })->with(['staging', 'testing']);

    it('can be overridden by the host app', function () {
        setEnvironment('production');
        Gate::define('viewWatch', fn ($user = null) => $user?->id === 1);

        expect(Gate::forUser(new TestUser(['id' => 1]))->allows('viewWatch'))->toBeTrue()
            ->and(Gate::forUser(new TestUser(['id' => 2]))->allows('viewWatch'))->toBeFalse();
    });
});

describe('Authorize middleware', function () {
    beforeEach(function () {
        Route::middleware(Authorize::class)->get('/guarded', fn () => 'secret');
    });

    it('lets requests through in the local environment', function () {
        setEnvironment('local');

        $this->get('/guarded')->assertOk()->assertSee('secret');
    });

    it('aborts with 403 in production', function () {
        setEnvironment('production');

        $this->get('/guarded')->assertForbidden();
    });

    it('lets a user through when the overridden gate allows them', function () {
        setEnvironment('production');
        Gate::define('viewWatch', fn ($user = null) => $user?->id === 1);

        $this->actingAs(new TestUser(['id' => 1]))->get('/guarded')->assertOk();
        $this->actingAs(new TestUser(['id' => 2]))->get('/guarded')->assertForbidden();
    });

    it('lets everyone through when Watch::auth returns true, regardless of the gate', function () {
        setEnvironment('production');
        Watch::auth(fn (Request $request) => $request->query('key') === 'open-sesame');

        $this->get('/guarded?key=open-sesame')->assertOk();
        $this->get('/guarded?key=wrong')->assertForbidden();
    });

    it('treats a throwing Watch::auth callback as denial and falls back to the gate', function () {
        setEnvironment('production');
        Watch::auth(fn () => throw new RuntimeException('auth broken'));

        $this->get('/guarded')->assertForbidden();
    });

    it('is the default dashboard middleware', function () {
        expect(config('watch.middleware'))->toContain('web', Authorize::class);
    });
});

describe('Watch facade', function () {
    it('registers filters on the recorder', function () {
        Watch::filter(fn (Entry $entry): bool => $entry->name !== 'drop me');

        trace();
        Watch::record(new Entry(type: 'log', name: 'drop me'));
        Watch::record(new Entry(type: 'log', name: 'keep me'));
        Watch::flush();

        expect(watchEvents('log')->pluck('name')->all())->toBe(['keep me']);
    });

    it('registers custom redactors', function () {
        Watch::redact(fn (Entry $entry): Entry => $entry->with(['name' => 'redacted '.$entry->name]));

        trace();
        Watch::record(new Entry(type: 'log', name: 'x'));
        Watch::flush();

        expect(watchEvents('log')->first()->name)->toBe('redacted x');
    });

    it('registers a user resolver', function () {
        Watch::user(fn () => 'custom-user');

        trace();
        Watch::record(new Entry(type: 'log', name: 'x'));
        Watch::flush();

        expect(watchEvents('log')->first()->user_id)->toBe('custom-user');
    });

    it('starts traces for custom executions', function () {
        $trace = Watch::start('job');

        Watch::record(new Entry(type: 'log', name: 'x'));
        Watch::flush();

        expect(watchEvents('log')->first()->trace_id)->toBe($trace->id);
    });
});
