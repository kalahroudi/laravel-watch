<?php

use Kalahroudi\Watch\Livewire\Ai;
use Kalahroudi\Watch\Livewire\Dashboard;
use Kalahroudi\Watch\Livewire\Events;
use Kalahroudi\Watch\Livewire\Page;
use Kalahroudi\Watch\Livewire\TraceShow;
use Kalahroudi\Watch\Storage\Metrics;
use Kalahroudi\Watch\Tests\Support\DashboardFixture;
use Livewire\Livewire;

beforeEach(function () {
    app()['env'] = 'local';

    $minute = 60_000;
    $day = 86_400_000;

    foreach ([
        'mail 30 minutes old' => 30 * $minute,
        'mail 3 hours old' => 3 * 60 * $minute,
        'mail 3 days old' => 3 * $day,
        'mail 20 days old' => 20 * $day,
        'mail 60 days old' => 60 * $day,
    ] as $name => $age) {
        seedEvent(['type' => 'mail', 'name' => $name, 'status' => 'sent', 'occurred_at' => nowMs() - $age]);
    }
});

afterEach(function () {
    app()['env'] = 'testing';
});

/** @return list<string> */
function mailGroups(string $period): array
{
    return collect(Livewire::test(Events::class, ['type' => 'mail'])->set('period', $period)->instance()->groups())->pluck('name')->sort()->values()->all();
}

it('defaults to the 24h window', function () {
    Livewire::test(Events::class, ['type' => 'mail'])
        ->assertSet('period', '24h')
        ->assertSee('mail 30 minutes old')
        ->assertSee('mail 3 hours old')
        ->assertDontSee('mail 3 days old');
});

it('widens the data range with the period', function (string $period, int $expected) {
    expect(mailGroups($period))->toHaveCount($expected);
})->with([
    ['1h', 1],
    ['24h', 2],
    ['7d', 3],
    ['30d', 4],
]);

it('keeps the right rows in every period', function () {
    expect(mailGroups('1h'))->toBe(['mail 30 minutes old'])
        ->and(mailGroups('7d'))->toBe(['mail 3 days old', 'mail 3 hours old', 'mail 30 minutes old'])
        ->and(mailGroups('30d'))->not->toContain('mail 60 days old');
});

it('falls back to the 24h window for an unknown period', function () {
    expect(mailGroups('bogus'))->toHaveCount(2);
});

it('switches the period of the side navigation counts', function () {
    expect(Livewire::test(Dashboard::class)->set('period', '1h')->instance()->typeCounts()['mail'])->toBe(1)
        ->and(Livewire::test(Dashboard::class)->set('period', '30d')->instance()->typeCounts()['mail'])->toBe(4);
});

it('reads the period from the url query string', function () {
    $component = Livewire::withQueryParams(['period' => '7d'])->test(Events::class, ['type' => 'mail']);

    expect($component->get('period'))->toBe('7d')
        ->and($component->instance()->groups())->toHaveCount(3);
});

it('renders the page for every period over http', function (string $period, string $visible, string $hidden) {
    $this->get('/watch/events/mail?period='.$period)
        ->assertOk()
        ->assertSee($visible)
        ->assertDontSee($hidden)
        ->assertSee('period '.$period);
})->with([
    ['1h', 'mail 30 minutes old', 'mail 3 hours old'],
    ['24h', 'mail 3 hours old', 'mail 3 days old'],
    ['7d', 'mail 3 days old', 'mail 20 days old'],
    ['30d', 'mail 20 days old', 'mail 60 days old'],
]);

it('renders the period switch with the active period highlighted', function () {
    $html = $this->get('/watch/events/mail?period=7d')->getContent();

    foreach (Page::PERIODS as $period) {
        expect($html)->toContain('>'.$period.'</a>');
    }

    expect($html)->toContain('period-btn active">7d</a>')
        ->and($html)->not->toContain('period-btn active">24h</a>')
        ->and($html)->toContain('/watch/events/mail?period=1h');
});

it('highlights 24h in the period switch by default', function () {
    $this->get('/watch/events/mail')->assertSee('period-btn active">24h</a>', false);
});

it('keeps other query parameters when switching the period', function () {
    $this->get('/watch/issues?status=all&period=1h')
        ->assertSee('status=all&amp;period=7d', false);
});

it('offers the four documented periods', function () {
    expect(Page::PERIODS)->toBe(['1h', '24h', '7d', '30d']);
});

it('moves the dashboard stats with the period', function () {
    seedEvent(['type' => 'request', 'name' => 'GET /recent', 'occurred_at' => nowMs() - 600_000]);
    seedEvent(['type' => 'request', 'name' => 'GET /old', 'occurred_at' => nowMs() - 3 * 86_400_000]);

    $requests = fn (string $period) => (new Metrics)->summary($period)['requests']['value'];

    expect($requests('1h'))->toBe(1)
        ->and($requests('24h'))->toBe(1)
        ->and($requests('7d'))->toBe(2);
});

it('re-labels the dashboard chart axis for every period', function (string $period, string $pattern) {
    $axis = Livewire::test(Dashboard::class)->set('period', $period)->instance()->axis();

    expect($axis)->toHaveCount(4);

    foreach ($axis as $label) {
        expect($label)->toMatch($pattern);
    }
})->with([
    ['1h', '/^\d{2}:\d{2}$/'],
    ['24h', '/^[A-Z][a-z]{2} \d{1,2}, \d{2}:\d{2}$/'],
    ['7d', '/^[A-Z][a-z]{2} \d{1,2}$/'],
    ['30d', '/^[A-Z][a-z]{2} \d{1,2}$/'],
]);

it('buckets the request series across the selected window', function () {
    seedEvent(['type' => 'request', 'name' => 'GET /recent', 'status' => '200', 'occurred_at' => nowMs() - 600_000]);

    $series = fn (string $period) => collect(Livewire::test(Dashboard::class)->set('period', $period)->instance()->series());

    expect($series('1h'))->toHaveCount(48)
        ->and($series('1h')->sum('ok'))->toBeGreaterThanOrEqual(1)
        ->and($series('30d')->first()['t'])->toBeLessThan($series('1h')->first()['t']);
});

it('filters the AI page agents by period', function () {
    seedEvent(['type' => 'ai', 'name' => 'App\\Ai\\Recent', 'payload' => ['model' => 'm'], 'occurred_at' => nowMs() - 600_000]);
    seedEvent(['type' => 'ai', 'name' => 'App\\Ai\\Old', 'payload' => ['model' => 'm'], 'occurred_at' => nowMs() - 3 * 86_400_000]);

    $agents = fn (string $period) => collect(Livewire::test(Ai::class)->set('period', $period)->instance()->agents())->pluck('agent')->sort()->values()->all();

    expect($agents('1h'))->toBe(['App\\Ai\\Recent'])
        ->and($agents('7d'))->toBe(['App\\Ai\\Old', 'App\\Ai\\Recent']);
});

it('shows the selected period on the AI page stat card', function () {
    $this->get('/watch/ai?period=7d')->assertSee('7d');
});

it('accepts the period on the trace page', function () {
    DashboardFixture::seed();

    $component = Livewire::withQueryParams(['period' => '30d'])->test(TraceShow::class, ['traceId' => DashboardFixture::REQUEST_TRACE]);

    expect($component->get('period'))->toBe('30d');
});
