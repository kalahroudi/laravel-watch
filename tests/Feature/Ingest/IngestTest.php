<?php

use Illuminate\Support\Facades\Event;
use Kalahroudi\Watch\Broadcasting\EventsIngested;
use Kalahroudi\Watch\Ingest\DirectIngester;
use Kalahroudi\Watch\Ingest\Ingester;
use Kalahroudi\Watch\Ingest\Pipeline;
use Kalahroudi\Watch\Ingest\SpoolIngester;
use Kalahroudi\Watch\Recorder\Entry;
use Kalahroudi\Watch\Storage\Models\Event as WatchEvent;

function spoolFiles(string $pattern = '*.ndjson'): array
{
    return glob(storage_path('watch/spool/'.$pattern)) ?: [];
}

describe('driver selection', function () {
    it('resolves the direct ingester by default', function () {
        expect(app(Ingester::class))->toBeInstanceOf(DirectIngester::class);
    });

    it('resolves the spool ingester when configured', function () {
        config(['watch.ingest.driver' => 'spool']);
        rebuildWatch();

        expect(app(Ingester::class))->toBeInstanceOf(SpoolIngester::class);
    });
});

describe('Pipeline', function () {
    it('persists entries with every column', function () {
        app(Pipeline::class)->process([
            entry('request', 'GET /x', [
                'status' => '200', 'durationMs' => 12.5, 'offsetMs' => 0.0, 'userId' => '9', 'deploy' => 'v2',
                'payload' => ['a' => ['b' => 'ü']], 'occurredAt' => 1_700_000_000_123,
            ]),
        ]);

        $row = watchEvents()->first();

        expect($row->trace_id)->toBe('01TESTTRACE000000000000000')
            ->and($row->type)->toBe('request')
            ->and($row->name)->toBe('GET /x')
            ->and($row->status)->toBe('200')
            ->and($row->duration_ms)->toBe(12.5)
            ->and($row->offset_ms)->toBe(0.0)
            ->and($row->user_id)->toBe('9')
            ->and($row->server)->toBe('test-server')
            ->and($row->deploy)->toBe('v2')
            ->and($row->payload)->toBe(['a' => ['b' => 'ü']])
            ->and($row->occurred_at)->toBe(1_700_000_000_123)
            ->and($row->group_hash)->toBe(sha1('request|GET /x'));
    });

    it('truncates names to 255 chars', function () {
        app(Pipeline::class)->process([entry('log', str_repeat('n', 400))]);

        expect(strlen(watchEvents()->first()->name))->toBe(255);
    });

    it('dispatches EventsIngested with counts per type', function () {
        Event::fake([EventsIngested::class]);

        app(Pipeline::class)->process([
            entry('query', 'a'), entry('query', 'b'), entry('query', 'c'),
            entry('request', 'GET /'),
            entry('log', 'l'),
        ]);

        Event::assertDispatchedTimes(EventsIngested::class, 1);
        Event::assertDispatched(EventsIngested::class, fn (EventsIngested $event) => $event->counts === ['query' => 3, 'request' => 1, 'log' => 1]);
        expect(watchEvents())->toHaveCount(5);
    });

    it('does not dispatch EventsIngested when broadcasting is off', function () {
        config(['watch.broadcast' => false]);
        Event::fake([EventsIngested::class]);

        app(Pipeline::class)->process([entry('query', 'a')]);

        Event::assertNotDispatched(EventsIngested::class);
        expect(watchEvents())->toHaveCount(1);
    });

    it('describes the broadcast on the private watch.dashboard channel', function () {
        $event = new EventsIngested(['query' => 2], 'T1');

        expect($event->broadcastOn()->name)->toBe('private-watch.dashboard')
            ->and($event->broadcastAs())->toBe('events.ingested')
            ->and($event->broadcastWith())->toBe(['counts' => ['query' => 2], 'trace_id' => 'T1']);
    });

    it('chunks large batches through the direct ingester', function () {
        $entries = [];

        foreach (range(1, 450) as $i) {
            $entries[] = entry('query', "q{$i}");
        }

        app(DirectIngester::class)->ingest($entries);

        expect(WatchEvent::query()->count())->toBe(450);
    });

    it('never throws into the caller when storage fails', function () {
        \Illuminate\Support\Facades\Schema::drop('watch_events');

        app(Pipeline::class)->process([entry('query', 'a')]);

        expect(true)->toBeTrue();
    });

    it('survives invalid UTF-8 in payloads', function () {
        app(Pipeline::class)->process([entry('log', 'bad', ['payload' => ['raw' => "ok \xB1\x31 bytes"]])]);

        expect(watchEvents())->toHaveCount(1);
    });
});

describe('SpoolIngester', function () {
    it('appends NDJSON, one valid JSON object per entry', function () {
        $ingester = new SpoolIngester;

        $ingester->ingest([entry('query', 'a', ['payload' => ['k' => 'ü']]), entry('log', 'b')]);

        $files = spoolFiles();

        expect($files)->toHaveCount(1)
            ->and(basename($files[0]))->toMatch('/^\d+-[0-9A-Z]{26}\.ndjson$/');

        $lines = array_values(array_filter(explode("\n", file_get_contents($files[0]))));

        expect($lines)->toHaveCount(2)
            ->and(json_decode($lines[0], true))->toMatchArray(['type' => 'query', 'name' => 'a', 'payload' => ['k' => 'ü']])
            ->and(json_decode($lines[1], true))->toMatchArray(['type' => 'log', 'name' => 'b']);
    });

    it('keeps appending to the same file across calls of one instance', function () {
        $ingester = new SpoolIngester;

        $ingester->ingest([entry('query', 'a')]);
        $ingester->ingest([entry('query', 'b')]);

        $files = spoolFiles();

        expect($files)->toHaveCount(1)
            ->and(array_filter(explode("\n", file_get_contents($files[0]))))->toHaveCount(2);
    });

    it('uses a separate file per instance (process)', function () {
        (new SpoolIngester)->ingest([entry('query', 'a')]);
        (new SpoolIngester)->ingest([entry('query', 'b')]);

        expect(spoolFiles())->toHaveCount(2);
    });

    it('writes nothing for an empty batch', function () {
        (new SpoolIngester)->ingest([]);

        expect(spoolFiles())->toBe([]);
    });

    it('is what the recorder uses when the spool driver is configured', function () {
        config(['watch.ingest.driver' => 'spool']);
        rebuildWatch();

        trace();
        \Illuminate\Support\Facades\DB::select('select 1 as spooled');
        terminateWatch();

        expect(watchEvents())->toHaveCount(0)->and(spoolFiles())->toHaveCount(1);
    });
});

describe('watch:agent', function () {
    it('ingests spool files and deletes them', function () {
        (new SpoolIngester)->ingest([
            entry('request', 'GET /a', ['status' => '200']),
            entry('query', 'select 1'),
        ]);
        (new SpoolIngester)->ingest([entry('log', 'hello')]);

        expect(spoolFiles())->toHaveCount(2);

        $this->artisan('watch:agent', ['--once' => true])->assertSuccessful();

        expect(watchEvents())->toHaveCount(3)
            ->and(watchEvents()->pluck('type')->sort()->values()->all())->toBe(['log', 'query', 'request'])
            ->and(spoolFiles())->toBe([])
            ->and(spoolFiles('*.processing'))->toBe([]);
    });

    it('runs the issue detector on spooled entries', function () {
        (new SpoolIngester)->ingest([entry('exception', RuntimeException::class, [
            'status' => 'unhandled',
            'payload' => ['message' => 'spooled', 'file' => '/a.php', 'line' => 3],
        ])]);

        $this->artisan('watch:agent', ['--once' => true])->assertSuccessful();

        expect(\Kalahroudi\Watch\Storage\Models\Issue::query()->count())->toBe(1);
    });

    it('processes more than one chunk of entries', function () {
        $entries = [];

        foreach (range(1, 450) as $i) {
            $entries[] = entry('query', "q{$i}");
        }

        (new SpoolIngester)->ingest($entries);

        $this->artisan('watch:agent', ['--once' => true])->assertSuccessful();

        expect(WatchEvent::query()->count())->toBe(450);
    });

    it('skips malformed lines and blank lines', function () {
        mkdir(storage_path('watch/spool'), 0755, true);
        file_put_contents(
            storage_path('watch/spool/1-X.ndjson'),
            json_encode(entry('query', 'good')->toArray())."\n\nnot json\n".json_encode(entry('query', 'good2')->toArray())."\n",
        );

        $this->artisan('watch:agent', ['--once' => true])->assertSuccessful();

        expect(watchEvents()->pluck('name')->all())->toBe(['good', 'good2'])->and(spoolFiles())->toBe([]);
    });

    it('is a no-op without a spool directory', function () {
        $this->artisan('watch:agent', ['--once' => true])->assertSuccessful();

        expect(watchEvents())->toHaveCount(0);
    });

    it('leaves files that were not claimed alone and ignores non-ndjson files', function () {
        mkdir(storage_path('watch/spool'), 0755, true);
        file_put_contents(storage_path('watch/spool/notes.txt'), 'keep me');

        $this->artisan('watch:agent', ['--once' => true])->assertSuccessful();

        expect(file_exists(storage_path('watch/spool/notes.txt')))->toBeTrue();
    });

    it('end to end: spool driver then agent yields the same rows as direct', function () {
        config(['watch.ingest.driver' => 'spool']);
        rebuildWatch();

        \Illuminate\Support\Facades\Route::get('/spooled', function () {
            \Illuminate\Support\Facades\DB::select('select 1 as via_spool');

            return 'ok';
        });

        trace();
        $this->get('/spooled');
        terminateWatch();

        expect(watchEvents())->toHaveCount(0);

        $this->artisan('watch:agent', ['--once' => true])->assertSuccessful();

        expect(watchEvents('request'))->toHaveCount(1)
            ->and(appQueries()->pluck('name')->all())->toContain('select 1 as via_spool')
            ->and(watchEvents()->pluck('trace_id')->filter()->unique())->toHaveCount(1);
    });
});
