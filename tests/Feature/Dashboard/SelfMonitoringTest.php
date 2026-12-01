<?php

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Kalahroudi\Watch\Storage\Models\Event;
use Kalahroudi\Watch\Tests\Support\DashboardFixture;
use Kalahroudi\Watch\Tests\Support\OtherCounter;
use Livewire\Livewire;

beforeEach(function () {
    DashboardFixture::allowEveryone();

    DashboardFixture::seed();

    $this->before = Event::query()->count();
});

/**
 * Perform a real Livewire update request for a watch component the way the
 * browser does: snapshot from the rendered page, X-Livewire header, JSON body.
 */
function livewireUpdate(object $test, string $path, array $calls = [], array $headers = []): Illuminate\Testing\TestResponse
{
    $html = $test->get($path)->assertOk()->getContent();

    $snapshot = DashboardFixture::snapshot($html);

    expect($snapshot)->not->toBe('');

    return $test->withHeaders(array_merge(['X-Livewire' => '1'], $headers))->postJson(Livewire::getUpdateUri(), [
        'components' => [['snapshot' => $snapshot, 'updates' => (object) [], 'calls' => $calls]],
    ]);
}

it('records nothing when pages under /watch are requested', function (string $path) {
    trace();
    $this->get($path)->assertOk();
    terminateWatch();

    expect(Event::query()->count())->toBe($this->before);
})->with([
    '/watch',
    '/watch/issues',
    '/watch/issues/1',
    '/watch/events/request',
    '/watch/events/query',
    '/watch/traces/'.DashboardFixture::REQUEST_TRACE,
    '/watch/ai',
    '/watch/watch.css',
    '/watch/watch.js',
]);

it('records no queries, requests or exceptions across several dashboard pages in one trace', function () {
    trace();

    foreach (['/watch', '/watch/issues', '/watch/ai', '/watch/events/request', '/watch/traces/'.DashboardFixture::REQUEST_TRACE] as $path) {
        $this->get($path)->assertOk();
    }

    terminateWatch();

    expect(Event::query()->count())->toBe($this->before)
        ->and(watchEvents('request'))->toHaveCount(1)
        ->and(watchEvents('query')->filter(fn ($event) => str_contains($event->name, 'watch_')))->toBeEmpty();
});

it('records nothing for a 403 on the dashboard', function () {
    Gate::define('viewWatch', fn ($user = null) => false);

    trace();
    $this->get('/watch')->assertForbidden();
    terminateWatch();

    expect(Event::query()->count())->toBe($this->before);
});

it('records nothing for a 404 under the watch path', function () {
    trace();
    $this->get('/watch/events/not-a-type')->assertNotFound();
    terminateWatch();

    expect(Event::query()->count())->toBe($this->before);
});

it('records nothing for a Livewire update of a watch component', function () {
    trace();
    $response = livewireUpdate($this, '/watch/issues/1', [['path' => '', 'method' => '$refresh', 'params' => []]]);
    terminateWatch();

    $response->assertOk();

    expect($response->json('components.0.snapshot'))->toBeString()
        ->and(Event::query()->count())->toBe($this->before);
});

it('records nothing for a Livewire update of the dashboard component', function () {
    trace();
    $response = livewireUpdate($this, '/watch', [['path' => '', 'method' => '$refresh', 'params' => []]]);
    terminateWatch();

    $response->assertOk();

    expect(Event::query()->count())->toBe($this->before);
});

it('records nothing for a watch-refresh dispatched through a real Livewire update', function () {
    trace();
    $response = livewireUpdate($this, '/watch/events/request', [['path' => '', 'method' => '__dispatch', 'params' => ['watch-refresh', []]]]);
    terminateWatch();

    $response->assertOk();

    expect(Event::query()->count())->toBe($this->before);
});

it('records nothing for a Livewire update that changes the data, e.g. an issue action', function () {
    $issue = DB::table('watch_issues')->first();

    trace();
    $response = livewireUpdate($this, '/watch/issues/'.$issue->number, [['path' => '', 'method' => 'resolve', 'params' => []]]);
    terminateWatch();

    $response->assertOk();

    expect(Event::query()->count())->toBe($this->before)
        ->and(DB::table('watch_issues')->where('id', $issue->id)->value('status'))->toBe('resolved');
});

it('identifies watch components in an update by the snapshot even without a referer', function () {
    trace();
    $response = livewireUpdate($this, '/watch/ai', [['path' => '', 'method' => '$refresh', 'params' => []]], ['Referer' => '']);
    terminateWatch();

    $response->assertOk();

    expect(Event::query()->count())->toBe($this->before);
});

it('records nothing when the update comes from a page under the watch path', function () {
    trace();
    $response = livewireUpdate($this, '/watch', [['path' => '', 'method' => '$refresh', 'params' => []]], ['Referer' => url('/watch/issues')]);
    terminateWatch();

    $response->assertOk();

    expect(Event::query()->count())->toBe($this->before);
});

it('control: a request outside /watch is still recorded', function () {
    Route::get('/outside', fn () => 'ok');

    trace();
    $this->get('/outside')->assertOk();
    terminateWatch();

    expect(Event::query()->count())->toBeGreaterThan($this->before)
        ->and(watchEvents('request')->pluck('name')->contains(fn ($name) => str_ends_with($name, 'outside')))->toBeTrue();
});

it('control: suppression is reset so the request after a dashboard request is recorded', function () {
    Route::get('/outside', fn () => 'ok');

    trace();
    $this->get('/watch')->assertOk();
    trace();
    $this->get('/outside')->assertOk();
    terminateWatch();

    expect(watchEvents('request')->filter(fn ($event) => str_ends_with($event->name, 'outside')))->toHaveCount(1);
});

it('control: a Livewire update of a non-watch component is recorded', function () {
    Livewire::component('other-counter', OtherCounter::class);
    Route::get('/counter', fn () => Blade::render('<livewire:other-counter />').'<script></script>');

    trace();
    $response = livewireUpdate($this, '/counter', [['path' => '', 'method' => 'increment', 'params' => []]]);
    terminateWatch();

    $response->assertOk();

    expect(Event::query()->count())->toBeGreaterThan($this->before);
});
