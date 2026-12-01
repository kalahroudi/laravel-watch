<?php

use Illuminate\Support\Facades\Event;
use Kalahroudi\Watch\Ingest\Pipeline;
use Kalahroudi\Watch\Issues\Events\IssueOpened;
use Kalahroudi\Watch\Issues\Events\IssueRegressed;
use Kalahroudi\Watch\Issues\Fingerprint;
use Kalahroudi\Watch\Recorder\Entry;
use Kalahroudi\Watch\Storage\Models\Issue;

function exceptionEntry(string $class = RuntimeException::class, string $file = '/app/Foo.php', int $line = 10, string $message = 'it broke', array $attributes = []): Entry
{
    return entry('exception', $class, array_merge([
        'status' => 'unhandled',
        'payload' => ['message' => $message, 'file' => $file, 'line' => $line],
    ], $attributes));
}

function ingest(Entry ...$entries): void
{
    app(Pipeline::class)->process(array_values($entries));
}

beforeEach(function () {
    config(['watch.broadcast' => false]);
});

describe('exceptions', function () {
    it('opens an issue for an exception with the documented fingerprint', function () {
        ingest(exceptionEntry());

        $issue = Issue::query()->first();

        expect(Issue::query()->count())->toBe(1)
            ->and($issue->type)->toBe('exception')
            ->and($issue->status)->toBe('open')
            ->and($issue->number)->toBe(1)
            ->and($issue->occurrences)->toBe(1)
            ->and($issue->title)->toBe('RuntimeException: it broke')
            ->and($issue->priority)->toBe('high')
            ->and($issue->fingerprint)->toBe(Fingerprint::exception(RuntimeException::class, '/app/Foo.php', 10))
            ->and($issue->last_trace_id)->toBe('01TESTTRACE000000000000000')
            ->and($issue->first_seen_at)->toBeInt()->toBeGreaterThan(0)
            ->and($issue->displayNumber())->toBe('WATCH-1');
    });

    it('uses medium priority for handled exceptions', function () {
        ingest(exceptionEntry(attributes: ['status' => 'handled']));

        expect(Issue::query()->first()->priority)->toBe('medium');
    });

    it('groups exceptions with the same class, file and line and counts occurrences', function () {
        ingest(exceptionEntry(message: 'first'));
        ingest(exceptionEntry(message: 'second'));
        ingest(exceptionEntry(message: 'third'), exceptionEntry(message: 'fourth'));

        $issue = Issue::query()->first();

        expect(Issue::query()->count())->toBe(1)
            ->and($issue->occurrences)->toBe(4)
            ->and($issue->title)->toBe('RuntimeException: first');
    });

    it('keeps one issue per fingerprint: different class, file or line open separate issues', function () {
        ingest(
            exceptionEntry(),
            exceptionEntry(class: LogicException::class),
            exceptionEntry(file: '/app/Bar.php'),
            exceptionEntry(line: 11),
        );

        expect(Issue::query()->count())->toBe(4);
    });

    it('updates last_seen_at and last_trace_id on repeat occurrences', function () {
        ingest(exceptionEntry());
        $first = Issue::query()->first();

        Issue::query()->update(['last_seen_at' => 1000, 'last_trace_id' => 'OLD']);

        ingest(exceptionEntry(attributes: ['traceId' => '01SECONDTRACE00000000000000']));

        $issue = $first->fresh();

        expect($issue->last_seen_at)->toBeGreaterThan(1000)
            ->and($issue->last_trace_id)->toBe('01SECONDTRACE00000000000000')
            ->and($issue->first_seen_at)->toBe($first->first_seen_at);
    });

    it('numbers issues sequentially', function () {
        ingest(exceptionEntry(line: 1), exceptionEntry(line: 2), exceptionEntry(line: 3));
        ingest(exceptionEntry(line: 4));

        expect(Issue::query()->orderBy('id')->pluck('number')->all())->toBe([1, 2, 3, 4]);
    });

    it('truncates the title to 255 characters', function () {
        ingest(exceptionEntry(message: str_repeat('m', 600)));

        expect(strlen(Issue::query()->first()->title))->toBe(255);
    });

    it('counts distinct users approximately', function () {
        ingest(exceptionEntry(attributes: ['userId' => '1']));
        ingest(exceptionEntry(attributes: ['userId' => '1']));
        ingest(exceptionEntry(attributes: ['userId' => '2']));
        ingest(exceptionEntry());

        expect(Issue::query()->first()->users)->toBe(2);
    });

    it('fires IssueOpened once, for new issues only', function () {
        Event::fake([IssueOpened::class, IssueRegressed::class]);

        ingest(exceptionEntry());
        ingest(exceptionEntry());

        Event::assertDispatchedTimes(IssueOpened::class, 1);
        Event::assertNotDispatched(IssueRegressed::class);
    });
});

describe('issue lifecycle', function () {
    it('reopens a resolved issue, clears resolved_at and fires IssueRegressed', function () {
        ingest(exceptionEntry());
        Issue::query()->update(['status' => 'resolved', 'resolved_at' => now()]);

        Event::fake([IssueOpened::class, IssueRegressed::class]);

        ingest(exceptionEntry());

        $issue = Issue::query()->first();

        expect($issue->status)->toBe('open')
            ->and($issue->resolved_at)->toBeNull()
            ->and($issue->occurrences)->toBe(2);

        Event::assertDispatchedTimes(IssueRegressed::class, 1);
        Event::assertNotDispatched(IssueOpened::class);
        Event::assertDispatched(IssueRegressed::class, fn (IssueRegressed $event) => $event->issue->is($issue));
    });

    it('only counts occurrences of an ignored issue without reopening or firing events', function () {
        ingest(exceptionEntry());
        Issue::query()->update(['status' => 'ignored']);

        Event::fake([IssueOpened::class, IssueRegressed::class]);

        ingest(exceptionEntry());

        expect(Issue::query()->first())->status->toBe('ignored')->occurrences->toBe(2);

        Event::assertNotDispatched(IssueOpened::class);
        Event::assertNotDispatched(IssueRegressed::class);
    });

    it('does not fire events for an already open issue', function () {
        ingest(exceptionEntry());

        Event::fake([IssueOpened::class, IssueRegressed::class]);

        ingest(exceptionEntry());

        Event::assertNothingDispatched();
    });
});

describe('route performance', function () {
    it('opens a performance issue per route when duration exceeds the default threshold', function () {
        ingest(entry('request', 'GET /slow', ['status' => '200', 'durationMs' => 1500.0]));

        $issue = Issue::query()->first();

        expect($issue->type)->toBe('performance')
            ->and($issue->title)->toBe('GET /slow took 1500ms (threshold 1000ms)')
            ->and($issue->priority)->toBe('medium')
            ->and($issue->fingerprint)->toBe(Fingerprint::performance('GET /slow'));
    });

    it('uses high priority at twice the threshold', function () {
        ingest(entry('request', 'GET /slow', ['durationMs' => 2000.0]));

        expect(Issue::query()->first()->priority)->toBe('high');
    });

    it('does not open an issue below the threshold', function () {
        ingest(entry('request', 'GET /fast', ['durationMs' => 999.0]), entry('request', 'GET /none'));

        expect(Issue::query()->count())->toBe(0);
    });

    it('treats the threshold as inclusive', function () {
        ingest(entry('request', 'GET /edge', ['durationMs' => 1000.0]));

        expect(Issue::query()->count())->toBe(1);
    });

    it('honours thresholds.request', function () {
        config(['watch.thresholds.request' => 200]);

        ingest(entry('request', 'GET /a', ['durationMs' => 250.0]));

        expect(Issue::query()->count())->toBe(1);
    });

    it('honours a per-route override in thresholds.routes', function () {
        config(['watch.thresholds.routes' => ['POST /checkout' => 3000, 'GET /report' => 100]]);

        ingest(
            entry('request', 'POST /checkout', ['durationMs' => 2500.0]),
            entry('request', 'GET /report', ['durationMs' => 150.0]),
            entry('request', 'GET /other', ['durationMs' => 500.0]),
        );

        $issues = Issue::query()->get();

        expect($issues)->toHaveCount(1)
            ->and($issues->first()->title)->toContain('GET /report')->toContain('threshold 100ms');
    });

    it('BUG: applies a thresholds.routes override keyed "METHOD /uri" (as documented) to a real request', function () {
        config(['watch.thresholds.routes' => ['GET /tight-route' => 5]]);

        \Illuminate\Support\Facades\Route::get('/tight-route', function () {
            usleep(30_000);

            return 'ok';
        });

        trace();
        $this->get('/tight-route');

        expect(Issue::query()->where('type', 'performance')->count())->toBe(1);
    });

    it('groups slow hits of the same route into one issue', function () {
        ingest(entry('request', 'GET /slow', ['durationMs' => 1500.0]));
        ingest(entry('request', 'GET /slow', ['durationMs' => 1800.0]));
        ingest(entry('request', 'GET /other', ['durationMs' => 1800.0]));

        expect(Issue::query()->count())->toBe(2)
            ->and(Issue::query()->where('type', 'performance')->orderBy('number')->first()->occurrences)->toBe(2);
    });

    it('drives the whole flow from a real slow request', function () {
        config(['watch.thresholds.request' => 20]);

        \Illuminate\Support\Facades\Route::get('/really-slow', function () {
            usleep(40_000);

            return 'ok';
        });

        trace();
        $this->get('/really-slow');

        $issue = Issue::query()->first();

        expect($issue)->not->toBeNull()
            ->and($issue->type)->toBe('performance')
            ->and($issue->title)->toContain('really-slow');
    });
});

describe('jobs', function () {
    it('opens a job issue when a job fails', function () {
        ingest(entry('job', 'App\\Jobs\\Charge', ['status' => 'failed', 'payload' => ['message' => 'card declined']]));

        $issue = Issue::query()->first();

        expect($issue->type)->toBe('job')
            ->and($issue->title)->toBe('Job App\\Jobs\\Charge failed: card declined')
            ->and($issue->priority)->toBe('high')
            ->and($issue->fingerprint)->toBe(Fingerprint::job('App\\Jobs\\Charge'));
    });

    it('ignores processed, queued and released jobs', function () {
        ingest(
            entry('job', 'A', ['status' => 'processed']),
            entry('job', 'B', ['status' => 'queued']),
            entry('job', 'C', ['status' => 'released']),
        );

        expect(Issue::query()->count())->toBe(0);
    });

    it('groups repeated failures of one job class', function () {
        ingest(entry('job', 'App\\Jobs\\Charge', ['status' => 'failed']));
        ingest(entry('job', 'App\\Jobs\\Charge', ['status' => 'failed']));

        expect(Issue::query()->count())->toBe(1)->and(Issue::query()->first()->occurrences)->toBe(2);
    });

    it('drives the whole flow from a real failed worker job', function () {
        useDatabaseQueue();

        \Kalahroudi\Watch\Tests\Support\FailingJob::dispatch();
        terminateWatch();
        $this->artisan('queue:work', ['--once' => true])->run();
        terminateWatch();

        $types = Issue::query()->pluck('type')->sort()->values()->all();

        expect($types)->toBe(['exception', 'job']);
    });
});

describe('slow queries and N+1', function () {
    it('opens a query issue for a slow query', function () {
        ingest(entry('query', 'select * from users', ['durationMs' => 1200.0]));

        $issue = Issue::query()->first();

        expect($issue->type)->toBe('query')
            ->and($issue->title)->toBe('Slow query (1200ms): select * from users')
            ->and($issue->priority)->toBe('medium');
    });

    it('does not open an issue for a query under the threshold', function () {
        ingest(entry('query', 'select 1', ['durationMs' => 999.0]));

        expect(Issue::query()->count())->toBe(0);
    });

    it('detects N+1 when the same normalized query repeats at least n_plus_one times in a trace', function () {
        $entries = [entry('request', 'GET /posts', ['durationMs' => 5.0, 'offsetMs' => 0.0])];

        foreach (range(1, 10) as $_) {
            $entries[] = entry('query', 'select * from comments where post_id = ?', ['durationMs' => 0.5]);
        }

        ingest(...$entries);

        $issue = Issue::query()->first();

        expect(Issue::query()->count())->toBe(1)
            ->and($issue->type)->toBe('query')
            ->and($issue->title)->toBe('Possible N+1: select * from comments where post_id = ? ran 10 times in GET /posts')
            ->and($issue->priority)->toBe('medium')
            ->and($issue->fingerprint)->toBe(Fingerprint::nPlusOne(sha1('query|select * from comments where post_id = ?'), 'GET /posts'));
    });

    it('does not flag N+1 below the threshold', function () {
        $entries = [entry('request', 'GET /posts', ['durationMs' => 5.0])];

        foreach (range(1, 9) as $_) {
            $entries[] = entry('query', 'select * from comments where post_id = ?', ['durationMs' => 0.5]);
        }

        ingest(...$entries);

        expect(Issue::query()->count())->toBe(0);
    });

    it('honours a custom n_plus_one threshold', function () {
        config(['watch.thresholds.n_plus_one' => 3]);

        ingest(
            entry('request', 'GET /posts', ['durationMs' => 5.0]),
            entry('query', 'select 1', ['durationMs' => 0.1]),
            entry('query', 'select 1', ['durationMs' => 0.1]),
            entry('query', 'select 1', ['durationMs' => 0.1]),
        );

        expect(Issue::query()->count())->toBe(1);
    });

    it('uses high priority at twice the threshold', function () {
        $entries = [entry('request', 'GET /posts', ['durationMs' => 5.0])];

        foreach (range(1, 20) as $_) {
            $entries[] = entry('query', 'select 1', ['durationMs' => 0.1]);
        }

        ingest(...$entries);

        expect(Issue::query()->first()->priority)->toBe('high');
    });

    it('counts per trace: the same query spread across traces is not N+1', function () {
        $entries = [];

        foreach (range(1, 10) as $i) {
            $entries[] = entry('query', 'select 1', ['durationMs' => 0.1, 'traceId' => "01TRACE{$i}"]);
        }

        ingest(...$entries);

        expect(Issue::query()->count())->toBe(0);
    });

    it('opens separate N+1 issues per root name', function () {
        $entries = [
            entry('request', 'GET /a', ['durationMs' => 5.0, 'traceId' => 'T1']),
            entry('request', 'GET /b', ['durationMs' => 5.0, 'traceId' => 'T2']),
        ];

        foreach (['T1', 'T2'] as $trace) {
            foreach (range(1, 10) as $_) {
                $entries[] = entry('query', 'select 1', ['durationMs' => 0.1, 'traceId' => $trace]);
            }
        }

        ingest(...$entries);

        expect(Issue::query()->count())->toBe(2);
    });

    it('detects N+1 from a real request hitting the database in a loop', function () {
        \Illuminate\Support\Facades\Route::get('/loop', function () {
            foreach (range(1, 12) as $i) {
                \Illuminate\Support\Facades\DB::select('select ? as n', [$i]);
            }

            return 'ok';
        });

        trace();
        $this->get('/loop');

        $issue = Issue::query()->where('type', 'query')->first();

        expect($issue)->not->toBeNull()
            ->and($issue->title)->toContain('Possible N+1: select ? as n ran 12 times')->toContain('loop');
    });

    it('does not collapse differing queries into one N+1 group', function () {
        $entries = [entry('request', 'GET /posts', ['durationMs' => 5.0])];

        foreach (range(1, 10) as $i) {
            $entries[] = entry('query', "select {$i} from t", ['durationMs' => 0.1]);
        }

        ingest(...$entries);

        expect(Issue::query()->count())->toBe(0);
    });
});

it('never breaks ingestion when issue detection fails', function () {
    \Illuminate\Support\Facades\Schema::drop('watch_issues');

    ingest(exceptionEntry());

    expect(watchEvents('exception'))->toHaveCount(1);
});
