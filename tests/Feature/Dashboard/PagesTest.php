<?php

use Kalahroudi\Watch\Livewire\Ai;
use Kalahroudi\Watch\Livewire\Dashboard;
use Kalahroudi\Watch\Livewire\Events;
use Kalahroudi\Watch\Livewire\IssueShow;
use Kalahroudi\Watch\Livewire\Issues;
use Kalahroudi\Watch\Livewire\TraceShow;
use Kalahroudi\Watch\Recorder\Entry;
use Kalahroudi\Watch\Storage\Models\Event;
use Kalahroudi\Watch\Storage\Models\Issue;
use Kalahroudi\Watch\Tests\Support\DashboardFixture;
use Livewire\Livewire;

beforeEach(function () {
    app()['env'] = 'local';
});

afterEach(function () {
    app()['env'] = 'testing';
});

function heading(string $title): string
{
    return '<h1>'.$title.'</h1>';
}

function pageTitle(string $title): string
{
    return '<title>'.$title.' · '.config('app.name', 'Laravel').'</title>';
}

describe('with seeded events', function () {
    beforeEach(fn () => DashboardFixture::seed());

    it('renders the dashboard with title, heading and every panel', function () {
        $this->get('/watch')
            ->assertOk()
            ->assertSee(pageTitle('Dashboard'), false)
            ->assertSee(heading('Dashboard'), false)
            ->assertSee('AI health digest')
            ->assertSee('Routes over threshold')
            ->assertSee('Open issues')
            ->assertSee('Scheduled tasks')
            ->assertSee('GET /posts')
            ->assertSee('App\Jobs\SendInvoice')
            ->assertSee('emails')
            ->assertSee('report:daily')
            ->assertDontSee('Nothing recorded yet for this period.');
    });

    it('BUG: renders the "Queues & jobs" panel title escaped exactly once', function () {
        $this->get('/watch')
            ->assertOk()
            ->assertSee('<h2>Queues &amp; jobs</h2>', false)
            ->assertDontSee('&amp;amp;', false);
    });

    it('shows the headline stats of the seeded data', function () {
        $component = Livewire::test(Dashboard::class);

        Event::query()->where('name', 'like', '%livewire-unit-test-endpoint%')->delete();

        $stats = collect($component->instance()->stats())->keyBy('label');

        expect($stats['Requests']['value'])->toBe('1')
            ->and($stats['P95 duration']['value'])->toBe('2s')
            ->and($stats['Exceptions']['value'])->toBe('1')
            ->and($stats['Job attempts']['value'])->toBe('1')
            ->and($stats['Users impacted']['value'])->toBe('1');
    });

    it('lists the detected issues on the dashboard', function () {
        Livewire::test(Dashboard::class)
            ->assertSee('PostBoom: Boom while rendering posts')
            ->assertSee('Job App\Jobs\SendInvoice failed: SMTP down');
    });

    it('lists the event types with their counts in the side navigation', function () {
        $html = $this->get('/watch')->getContent();

        foreach (Entry::TYPES as $type) {
            expect($html)->toContain(route('watch.events', ['type' => $type]));
        }

        expect($html)->toContain('Outgoing requests')->toContain('AI calls')->toContain('Scheduled tasks');
    });

    it('renders the issues page with title and the open issues', function () {
        $this->get('/watch/issues')
            ->assertOk()
            ->assertSee(pageTitle('Issues'), false)
            ->assertSee(heading('Issues'), false)
            ->assertSee('Boom while rendering posts')
            ->assertSee('SMTP down')
            ->assertSee('GET /posts took 2000ms')
            ->assertSee('WATCH-1');
    });

    it('renders an issue page with the number and title in the page title and heading', function () {
        $issue = Issue::query()->where('type', 'exception')->firstOrFail();

        $this->get('/watch/issues/'.$issue->number)
            ->assertOk()
            ->assertSee(pageTitle($issue->displayNumber().' · '.$issue->title), false)
            ->assertSee(heading($issue->displayNumber().' · '.$issue->title), false)
            ->assertSee('Boom while rendering posts')
            ->assertSee('Stack trace')
            ->assertSee('App\Posts::show()', false)
            ->assertSee('vendor/…/Router.php', false)
            ->assertSee('AI root-cause analysis')
            ->assertSee('Analyse with AI')
            ->assertSee('GET /posts');
    });

    it('renders every event type page with its label as title and heading', function (string $type, string $label) {
        $this->get('/watch/events/'.$type)
            ->assertOk()
            ->assertSee(pageTitle($label), false)
            ->assertSee(heading($label), false)
            ->assertSee(DashboardFixture::NAMES[$type])
            ->assertDontSee('recorded in this period.');
    })->with(fn () => collect([
        'request' => 'Requests',
        'outgoing_request' => 'Outgoing requests',
        'job' => 'Jobs',
        'query' => 'Queries',
        'cache' => 'Cache',
        'mail' => 'Mail',
        'notification' => 'Notifications',
        'command' => 'Commands',
        'scheduled_task' => 'Scheduled tasks',
        'log' => 'Logs',
        'exception' => 'Exceptions',
        'ai' => 'AI calls',
    ])->map(fn (string $label, string $type) => [$type, $label])->all());

    it('covers every entry type with a fixture event', function () {
        expect(array_keys(DashboardFixture::NAMES))->toEqualCanonicalizing(Entry::TYPES);
    });

    it('renders the stats of a group on the events page', function () {
        Livewire::test(Events::class, ['type' => 'job'])
            ->assertSee('App\Jobs\SendInvoice')
            ->assertSee('100%');
    });

    it('shows the recent occurrences with a trace link when a group is selected', function () {
        $component = Livewire::test(Events::class, ['type' => 'request']);
        $index = collect($component->instance()->groups())->search(fn (array $group) => $group['name'] === 'GET /posts');

        $component
            ->assertSet('selected', null)
            ->call('select', $index)
            ->assertSet('selected', $index)
            ->assertSee('Recent occurrences')
            ->assertSeeHtml('/watch/traces/'.DashboardFixture::REQUEST_TRACE)
            ->call('select', $index)
            ->assertSet('selected', null)
            ->assertDontSee('Recent occurrences');
    });

    it('answers 404 for an unknown event type', function (string $type) {
        $this->get('/watch/events/'.$type)->assertNotFound();
    })->with(['nope', 'Request', 'requests', 'scheduled-task']);

    it('renders the trace page with title, heading, facts and the timeline', function () {
        $this->get('/watch/traces/'.DashboardFixture::REQUEST_TRACE)
            ->assertOk()
            ->assertSee(pageTitle('Trace'), false)
            ->assertSee(heading('Trace'), false)
            ->assertSee('GET /posts')
            ->assertSee('Timeline')
            ->assertSee('Peak memory')
            ->assertSee('20 MB')
            ->assertSee('#7')
            ->assertSee('test-server')
            ->assertSee('Unhandled exception')
            ->assertSee('PostBoom')
            ->assertSee('Boom while rendering posts')
            ->assertSee('Logs in this trace')
            ->assertSee('Something happened')
            ->assertSee('Open issue WATCH-')
            ->assertSee('Requests');
    });

    it('positions the timeline items by their offset within the root duration', function () {
        $component = Livewire::test(TraceShow::class, ['traceId' => DashboardFixture::REQUEST_TRACE]);
        $spans = collect($component->instance()->spans());

        $query = $spans->firstWhere('kind', 'QUERY');
        $cache = $spans->firstWhere('kind', 'CACHE');
        $exception = $spans->firstWhere('kind', 'EXCEPTION');
        $mail = $spans->firstWhere('kind', 'MAIL');

        expect($component->instance()->totalMs())->toBe(2000.0)
            ->and($query['left'])->toBe(25.0)
            ->and($query['width'])->toBe(10.0)
            ->and($query['duration'])->toBe('200ms')
            ->and($cache['left'])->toBe(50.0)
            ->and($cache['width'])->toBe(0.3)
            ->and($exception['left'])->toBe(75.0)
            ->and($mail['left'])->toBe(95.0)
            ->and($spans->pluck('left')->all())->toBe($spans->pluck('left')->sort()->values()->all())
            ->and($spans)->toHaveCount(8);

        $component
            ->assertSeeHtml('left: 25%; width: 10%;')
            ->assertSeeHtml('left: 50%; width: 0.3%;')
            ->assertSeeHtml('left: 75%;')
            ->assertSeeInOrder(['select * from posts', 'hit  posts-cache-key', 'PostBoom', 'Something happened', 'sent  Welcome mail']);
    });

    it('labels every span kind on the timeline', function () {
        $kinds = collect(Livewire::test(TraceShow::class, ['traceId' => DashboardFixture::REQUEST_TRACE])->instance()->spans())->pluck('kind')->sort()->values()->all();

        expect($kinds)->toBe(['AI', 'CACHE', 'EXCEPTION', 'HTTP', 'LOG', 'MAIL', 'NOTIF', 'QUERY']);
    });

    it('renders the trace of a job with a back link to the jobs', function () {
        $this->get('/watch/traces/'.DashboardFixture::JOB_TRACE)
            ->assertOk()
            ->assertSee('App\Jobs\SendInvoice')
            ->assertSee('&larr; Jobs', false)
            ->assertSee(route('watch.events', ['type' => 'job']), false);
    });

    it('renders the trace of a request with a back link to the requests', function () {
        $this->get('/watch/traces/'.DashboardFixture::REQUEST_TRACE)
            ->assertSee('&larr; Requests', false)
            ->assertSee(route('watch.events', ['type' => 'request']), false);
    });

    it('BUG: marks the root of a failed job trace with the error badge, not the ok one', function () {
        $html = Livewire::test(TraceShow::class, ['traceId' => DashboardFixture::JOB_TRACE])->html();

        expect($html)->toContain('badge-error')->not->toContain('badge-ok');
    });

    it('uses the offset of a trace without a duration to size the timeline', function () {
        seedEvent(['trace_id' => 'NODURATION', 'type' => 'command', 'name' => 'x:y', 'status' => '0', 'duration_ms' => null, 'offset_ms' => 0.0]);
        seedEvent(['trace_id' => 'NODURATION', 'type' => 'query', 'name' => 'select 1', 'offset_ms' => 100.0, 'duration_ms' => 100.0]);

        $component = Livewire::test(TraceShow::class, ['traceId' => 'NODURATION']);

        expect($component->instance()->totalMs())->toBe(200.0)
            ->and($component->instance()->spans()[0]['left'])->toBe(50.0);
    });

    it('renders the AI page with the agents, totals and daily spend', function () {
        $this->get('/watch/ai')
            ->assertOk()
            ->assertSee(pageTitle('Laravel AI'), false)
            ->assertSee(heading('Laravel AI'), false)
            ->assertSee('App\Ai\SupportAgent')
            ->assertSee('gpt-test')
            ->assertSee('Daily spend')
            ->assertSee('Ask Watch')
            ->assertSee('$0.50')
            ->assertSee('1.5k')
            ->assertSee('no budget set')
            ->assertDontSee('No AI activity recorded in this period.');
    });

    it('computes the AI totals', function () {
        $totals = Livewire::test(Ai::class)->instance()->totals();

        expect($totals)->toBe(['calls' => 1, 'tokensIn' => 1000, 'tokensOut' => 500, 'cost' => 0.5, 'errors' => 0, 'failurePct' => 0.0]);
    });

    it('shows the share of the daily budget spent on the AI page', function () {
        config(['watch.ai.daily_budget' => 1]);

        Livewire::test(Ai::class)->assertSee('50% of daily budget');
    });

    it('renders the Ask Watch component on the AI page', function () {
        Livewire::test(Ai::class)->assertSeeLivewire('watch.ask-watch');
    });

    it('links back to the dashboard from sub pages but not from the dashboard', function () {
        $this->get('/watch/ai')->assertSee('&larr; Dashboard', false);
        $this->get('/watch')->assertDontSee('&larr; Dashboard', false);
    });
});

describe('without data', function () {
    it('shows the empty state on the dashboard', function () {
        $this->get('/watch')
            ->assertOk()
            ->assertSee('Nothing recorded yet for this period.')
            ->assertSee('No open issues.')
            ->assertSee('No route exceeded its latency threshold.')
            ->assertSee('No job activity in this period.')
            ->assertSee('No scheduled tasks ran in this period.')
            ->assertSee('No digest yet.');
    });

    it('shows the empty state on the issues page', function () {
        $this->get('/watch/issues')
            ->assertOk()
            ->assertSee('No issues recorded yet.')
            ->assertSee('Select an issue to see its detail.');
    });

    it('shows a not-found state for an unknown issue', function () {
        $this->get('/watch/issues/999')
            ->assertOk()
            ->assertSee(heading('Issue'), false)
            ->assertSee('Issue not found.');
    });

    it('shows the empty state for every event type', function (string $type, string $label) {
        $this->get('/watch/events/'.$type)
            ->assertOk()
            ->assertSee('No '.$label.' recorded in this period.');
    })->with([
        ['request', 'Requests'],
        ['outgoing_request', 'Outgoing requests'],
        ['job', 'Jobs'],
        ['query', 'Queries'],
        ['cache', 'Cache'],
        ['mail', 'Mail'],
        ['notification', 'Notifications'],
        ['command', 'Commands'],
        ['scheduled_task', 'Scheduled tasks'],
        ['log', 'Logs'],
        ['exception', 'Exceptions'],
        ['ai', 'AI calls'],
    ]);

    it('shows a not-found state for an unknown trace', function () {
        $this->get('/watch/traces/does-not-exist')
            ->assertOk()
            ->assertSee(heading('Trace'), false)
            ->assertSee('Trace not found.')
            ->assertDontSee('Timeline');
    });

    it('shows the empty state on the AI page', function () {
        $this->get('/watch/ai')
            ->assertOk()
            ->assertSee('No AI activity recorded in this period.')
            ->assertSee('no budget set');
    });

    it('renders the navigation with zero counts', function () {
        $html = $this->get('/watch')->assertOk()->getContent();

        expect(substr_count($html, '<span class="nav-count">0</span>'))->toBe(2 + count(Entry::TYPES));
    });
});

describe('issue detail inside the issues page', function () {
    it('embeds the issue component for the selected issue', function () {
        $issue = makeIssue(['title' => 'Embedded issue']);

        Livewire::test(Issues::class)
            ->assertSet('selected', $issue->id)
            ->assertSeeLivewire(IssueShow::class)
            ->assertSee('Embedded issue');
    });
});
