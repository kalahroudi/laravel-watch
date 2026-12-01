<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Kalahroudi\Watch\Facades\Watch;
use Kalahroudi\Watch\Tests\Support\DashboardFixture;
use Kalahroudi\Watch\Tests\Support\TeapotMiddleware;
use Kalahroudi\Watch\Tests\Support\TestUser;

dataset('watch pages', [
    'dashboard' => '/watch',
    'issues' => '/watch/issues',
    'issue show' => '/watch/issues/1',
    'events' => '/watch/events/request',
    'trace' => '/watch/traces/'.DashboardFixture::REQUEST_TRACE,
    'ai' => '/watch/ai',
]);

afterEach(function () {
    app()['env'] = 'testing';
});

describe('gate', function () {
    it('answers 403 on every page in production when the host app defines no gate', function (string $path) {
        app()['env'] = 'production';

        $this->get($path)->assertForbidden();
    })->with('watch pages');

    it('answers 403 in the default testing environment too', function () {
        $this->get('/watch')->assertForbidden();
    });

    it('answers 200 in the local environment', function (string $path) {
        app()['env'] = 'local';

        DashboardFixture::seed();

        $this->get($path)->assertOk();
    })->with('watch pages');

    it('answers 200 in production once the viewWatch gate allows', function (string $path) {
        app()['env'] = 'production';
        DashboardFixture::allowEveryone();

        $this->get($path)->assertOk();
    })->with('watch pages');

    it('lets only the users the gate allows through', function () {
        app()['env'] = 'production';
        Gate::define('viewWatch', fn ($user = null) => $user?->id === 1);

        $this->get('/watch')->assertForbidden();
        $this->actingAs(new TestUser(['id' => 2]))->get('/watch')->assertForbidden();
        $this->actingAs(new TestUser(['id' => 1]))->get('/watch')->assertOk();
    });

    it('lets requests through when Watch::auth returns true', function () {
        app()['env'] = 'production';
        Watch::auth(fn (Request $request) => $request->query('key') === 'open-sesame');

        $this->get('/watch?key=open-sesame')->assertOk();
        $this->get('/watch?key=nope')->assertForbidden();
    });

    it('does not render any dashboard markup in the 403 response', function () {
        app()['env'] = 'production';
        DashboardFixture::seed();

        $this->get('/watch')
            ->assertForbidden()
            ->assertDontSee(DashboardFixture::NAMES['request']);
    });
});

describe('middleware config', function () {
    it('guards the pages with the Authorize middleware by default', function () {
        expect(app('router')->getRoutes()->getByName('watch.dashboard')->gatherMiddleware())
            ->toContain('web', \Kalahroudi\Watch\Http\Middleware\Authorize::class);
    });

    it('drops the guard when watch.middleware no longer lists Authorize', function () {
        app()['env'] = 'production';
        config(['watch.middleware' => ['web']]);
        DashboardFixture::reloadRoutes();

        $this->get('/watch')->assertOk();
        $this->get('/watch/issues')->assertOk();
    });

    it('runs custom middleware listed in watch.middleware', function () {
        app()['env'] = 'local';
        config(['watch.middleware' => ['web', TeapotMiddleware::class]]);
        DashboardFixture::reloadRoutes();

        $this->get('/watch')->assertStatus(418);
    });

    it('serves the dashboard under a custom watch.path', function () {
        app()['env'] = 'local';
        config(['watch.path' => 'monitor']);
        DashboardFixture::reloadRoutes();

        $this->get('/monitor')->assertOk()->assertSee('<h1>Dashboard</h1>', false);
        $this->get('/monitor/issues')->assertOk();
    });

    it('keeps enforcing the gate on a custom watch.path', function () {
        app()['env'] = 'production';
        config(['watch.path' => 'monitor']);
        DashboardFixture::reloadRoutes();

        $this->get('/monitor')->assertForbidden();
    });
});
