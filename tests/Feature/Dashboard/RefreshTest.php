<?php

use Kalahroudi\Watch\Livewire\Ai;
use Kalahroudi\Watch\Livewire\AskWatch;
use Kalahroudi\Watch\Livewire\Dashboard;
use Kalahroudi\Watch\Livewire\Events;
use Kalahroudi\Watch\Livewire\IssueShow;
use Kalahroudi\Watch\Livewire\Issues;
use Kalahroudi\Watch\Storage\Models\Issue;
use Kalahroudi\Watch\Livewire\TraceShow;
use Kalahroudi\Watch\Tests\Support\DashboardFixture;
use Livewire\Livewire;

beforeEach(function () {
    app()['env'] = 'local';
});

afterEach(function () {
    app()['env'] = 'testing';
});

dataset('refreshable components', [
    'dashboard' => [Dashboard::class, []],
    'issues' => [Issues::class, []],
    'issue show' => [IssueShow::class, ['number' => 1]],
    'events' => [Events::class, ['type' => 'mail']],
    'trace' => [TraceShow::class, ['traceId' => DashboardFixture::REQUEST_TRACE]],
    'ai' => [Ai::class, []],
    'ask watch' => [AskWatch::class, []],
]);

it('listens for watch-refresh', function (string $component, array $params) {
    $listeners = Livewire::test($component, $params)->effects['listeners'] ?? [];

    expect($listeners)->toContain('watch-refresh');
})->with('refreshable components');

it('accepts the watch-refresh event without error', function (string $component, array $params) {
    Livewire::test($component, $params)->dispatch('watch-refresh')->assertOk();
})->with('refreshable components');

it('re-renders the dashboard with new data on watch-refresh', function () {
    $component = Livewire::test(Dashboard::class)->assertSee('Nothing recorded yet for this period.');

    DashboardFixture::seed();

    $component
        ->dispatch('watch-refresh')
        ->assertDontSee('Nothing recorded yet for this period.')
        ->assertSee('GET /posts')
        ->assertSee('report:daily');
});

it('re-renders the events table on watch-refresh', function () {
    $component = Livewire::test(Events::class, ['type' => 'mail'])->assertSee('No Mail recorded in this period.');

    seedEvent(['type' => 'mail', 'name' => 'Fresh mail', 'status' => 'sent']);

    $component->dispatch('watch-refresh')->assertSee('Fresh mail')->assertDontSee('No Mail recorded in this period.');
});

it('re-renders the issues list on watch-refresh', function () {
    $component = Livewire::test(Issues::class)->assertSee('No issues recorded yet.');

    makeIssue(['title' => 'Just arrived']);

    $component->dispatch('watch-refresh')->assertSee('Just arrived');
});

it('re-renders the trace timeline on watch-refresh', function () {
    $component = Livewire::test(TraceShow::class, ['traceId' => 'LATE'])->assertSee('Trace not found.');

    seedEvent(['trace_id' => 'LATE', 'type' => 'request', 'name' => 'GET /late', 'duration_ms' => 100.0]);

    $component->dispatch('watch-refresh')->assertSee('GET /late')->assertDontSee('Trace not found.');
});

it('re-renders the AI usage on watch-refresh', function () {
    $component = Livewire::test(Ai::class)->assertSee('No AI activity recorded in this period.');

    seedEvent(['type' => 'ai', 'name' => 'App\\Ai\\Late', 'payload' => ['model' => 'gpt-test']]);

    $component->dispatch('watch-refresh')->assertSee('App\Ai\Late');
});

it('re-renders an open issue on watch-refresh', function () {
    $issue = makeIssue(['title' => 'Before']);

    $component = Livewire::test(IssueShow::class, ['number' => $issue->number])->assertSee('Before');

    Issue::query()->whereKey($issue->id)->update(['title' => 'After', 'occurrences' => 9]);

    $component->dispatch('watch-refresh')->assertSee('9 events');
});

describe('polling', function () {
    it('does not poll when broadcasting is on', function () {
        config(['watch.broadcast' => true]);

        $this->get('/watch')->assertOk()->assertDontSee('wire:poll', false);
    });

    it('polls on every page when broadcasting is off', function (string $path) {
        config(['watch.broadcast' => false]);

        DashboardFixture::seed();

        $this->get($path)->assertOk()->assertSee('wire:poll.15s.visible', false);
    })->with([
        '/watch',
        '/watch/issues',
        '/watch/issues/1',
        '/watch/events/request',
        '/watch/traces/'.DashboardFixture::REQUEST_TRACE,
        '/watch/ai',
    ]);

    it('does not poll on any page when broadcasting is on', function (string $path) {
        config(['watch.broadcast' => true]);

        DashboardFixture::seed();

        $this->get($path)->assertOk()->assertDontSee('wire:poll', false);
    })->with([
        '/watch',
        '/watch/issues',
        '/watch/issues/1',
        '/watch/events/request',
        '/watch/traces/'.DashboardFixture::REQUEST_TRACE,
        '/watch/ai',
    ]);

    it('uses watch.poll_seconds as the polling interval', function () {
        config(['watch.broadcast' => false, 'watch.poll_seconds' => 5]);

        $this->get('/watch')->assertSee('wire:poll.5s.visible', false);
    });

    it('renders the poll attribute in the component markup', function () {
        config(['watch.broadcast' => false]);

        Livewire::test(Dashboard::class)->assertSeeHtml('wire:poll.15s.visible');
    });

    it('omits the poll attribute in the component markup when broadcasting', function () {
        config(['watch.broadcast' => true]);

        Livewire::test(Dashboard::class)->assertDontSeeHtml('wire:poll');
    });
});

it('ships a script that forwards broadcast events as watch-refresh', function () {
    $js = file_get_contents(dirname(__DIR__, 3).'/resources/dist/watch.js');

    expect($js)->toContain('watch-refresh')->toContain('watch.dashboard');
});
