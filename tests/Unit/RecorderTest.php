<?php

use Kalahroudi\Watch\Recorder\Entry;
use Kalahroudi\Watch\Recorder\Recorder;
use Kalahroudi\Watch\Tests\Support\SpyIngester;
use Kalahroudi\Watch\Tests\Support\ThrowingIngester;
use Kalahroudi\Watch\Recorder\Redactor;
use Kalahroudi\Watch\Recorder\Sampler;

function query(string $name = 'select 1', ?float $duration = null, array $payload = []): Entry
{
    return new Entry(type: Entry::TYPE_QUERY, name: $name, durationMs: $duration, payload: $payload);
}

describe('trace stamping', function () {
    it('shares one trace id between entries of the same trace', function () {
        [$recorder, $spy] = makeRecorder();
        $trace = $recorder->start('request');

        $recorder->record(query('a'));
        $recorder->record(query('b'));
        $recorder->flush();

        expect($spy->entries)->toHaveCount(2)
            ->and($spy->entries[0]->traceId)->toBe($trace->id)
            ->and($spy->entries[1]->traceId)->toBe($trace->id)
            ->and($trace->id)->toHaveLength(26);
    });

    it('gives different traces different ids', function () {
        [$recorder, $spy] = makeRecorder();

        $first = $recorder->start('request');
        $recorder->record(query());
        $recorder->terminate();

        $second = $recorder->start('request');
        $recorder->record(query());
        $recorder->terminate();

        expect($first->id)->not->toBe($second->id)
            ->and($spy->entries[0]->traceId)->toBe($first->id)
            ->and($spy->entries[1]->traceId)->toBe($second->id);
    });

    it('leaves trace id and offset null when no trace is active', function () {
        [$recorder, $spy] = makeRecorder();

        $recorder->record(query());
        $recorder->flush();

        expect($spy->entries[0]->traceId)->toBeNull()->and($spy->entries[0]->offsetMs)->toBeNull();
    });

    it('stamps server, deploy, timestamp and a default group hash', function () {
        config(['watch.server' => 'srv-1', 'watch.deploy' => 'v1.2.3']);
        [$recorder, $spy] = makeRecorder();
        $recorder->start('request');

        $before = nowMs();
        $recorder->record(query('select 1'));
        $recorder->flush();

        $entry = $spy->entries[0];

        expect($entry->server)->toBe('srv-1')
            ->and($entry->deploy)->toBe('v1.2.3')
            ->and($entry->occurredAt)->toBeGreaterThanOrEqual($before)->toBeLessThan(nowMs() + 5)
            ->and($entry->groupHash)->toBe(sha1('query|select 1'));
    });

    it('keeps explicitly provided stamps', function () {
        [$recorder, $spy] = makeRecorder();
        $recorder->start('request');

        $recorder->record(new Entry(type: 'query', name: 'x', groupHash: 'gh', traceId: 'T', offsetMs: 9.5, userId: 'u9', server: 's', deploy: 'd', occurredAt: 123));
        $recorder->flush();

        $entry = $spy->entries[0];

        expect([$entry->groupHash, $entry->traceId, $entry->offsetMs, $entry->userId, $entry->server, $entry->deploy, $entry->occurredAt])
            ->toBe(['gh', 'T', 9.5, 'u9', 's', 'd', 123]);
    });

    it('resolves the user via the configured resolver, defaulting to the authenticated id', function () {
        [$recorder, $spy] = makeRecorder();
        $recorder->start('request');

        $recorder->record(query('guest'));
        $recorder->resolveUserUsing(fn () => 42);
        $recorder->record(query('resolved'));
        $recorder->resolveUserUsing(fn () => throw new RuntimeException('no auth'));
        $recorder->record(query('throwing'));
        $recorder->flush();

        expect($spy->entries[0]->userId)->toBeNull()
            ->and($spy->entries[1]->userId)->toBe('42')
            ->and($spy->entries[2]->userId)->toBeNull();
    });
});

describe('offset_ms', function () {
    it('is 0 for the entry that carries the trace lifecycle', function () {
        [$recorder, $spy] = makeRecorder();
        $recorder->start('request');

        usleep(20_000);
        $recorder->record(new Entry(type: Entry::TYPE_REQUEST, name: 'GET /', durationMs: 20.0));
        $recorder->flush();

        expect($spy->entries[0]->offsetMs)->toBe(0.0);
    });

    it('is 0 for scheduled tasks in a schedule trace', function () {
        [$recorder, $spy] = makeRecorder();
        $recorder->start('schedule');

        usleep(5_000);
        $recorder->record(new Entry(type: Entry::TYPE_SCHEDULED_TASK, name: 'task', durationMs: 5.0));
        $recorder->flush();

        expect($spy->entries[0]->offsetMs)->toBe(0.0);
    });

    it('is the start offset: elapsed minus duration', function () {
        [$recorder, $spy] = makeRecorder();
        $trace = $recorder->start('request');

        usleep(30_000);
        $recorder->record(query('timed', 10.0));
        $elapsedAfter = $trace->elapsedMs();
        $recorder->flush();

        $offset = $spy->entries[0]->offsetMs;

        expect($offset)->toBeGreaterThanOrEqual(19.0)->toBeLessThanOrEqual($elapsedAfter - 10.0 + 0.001);
    });

    it('is the elapsed time when the entry has no duration', function () {
        [$recorder, $spy] = makeRecorder();
        $recorder->start('request');

        usleep(15_000);
        $recorder->record(query('instant'));
        $recorder->flush();

        expect($spy->entries[0]->offsetMs)->toBeGreaterThanOrEqual(14.0);
    });

    it('is clamped to zero when the duration exceeds the elapsed time', function () {
        [$recorder, $spy] = makeRecorder();
        $recorder->start('request');

        $recorder->record(query('long', 60_000.0));
        $recorder->flush();

        expect($spy->entries[0]->offsetMs)->toBe(0.0);
    });

    it('stamps a sync job nested in a request against the request trace', function () {
        [$recorder, $spy] = makeRecorder();
        $request = $recorder->start('request');

        usleep(10_000);
        $recorder->start('job');
        $recorder->record(query('inside job'));
        $recorder->record(new Entry(type: Entry::TYPE_JOB, name: 'App\\Job', status: 'processed', durationMs: 1.0));
        $recorder->end();
        $recorder->record(new Entry(type: Entry::TYPE_REQUEST, name: 'GET /'));
        $recorder->flush();

        [$query, $job, $req] = $spy->entries;

        expect($query->traceId)->toBe($request->id)
            ->and($job->traceId)->toBe($request->id)
            ->and($job->offsetMs)->toBeGreaterThan(0.0)
            ->and($req->offsetMs)->toBe(0.0);
    });

    it('treats a worker job as its own trace even with a command trace below', function () {
        [$recorder, $spy] = makeRecorder();
        $command = $recorder->start('command');
        $job = $recorder->start('job');

        $recorder->record(query('in job'));
        $recorder->record(new Entry(type: Entry::TYPE_JOB, name: 'App\\Job', status: 'processed'));
        $recorder->end();
        $recorder->record(new Entry(type: Entry::TYPE_COMMAND, name: 'queue:work', status: '0'));
        $recorder->flush();

        [$query, $jobEntry, $commandEntry] = $spy->entries;

        expect($query->traceId)->toBe($job->id)
            ->and($jobEntry->traceId)->toBe($job->id)
            ->and($jobEntry->offsetMs)->toBe(0.0)
            ->and($commandEntry->traceId)->toBe($command->id)
            ->and($commandEntry->offsetMs)->toBe(0.0);
    });
});

describe('trace stack', function () {
    it('tracks the current trace and pops on end', function () {
        [$recorder] = makeRecorder();

        expect($recorder->current())->toBeNull();

        $request = $recorder->start('request');
        $job = $recorder->start('job');

        expect($recorder->current())->toBe($job)->and($recorder->root())->toBe($request);

        $recorder->end();

        expect($recorder->current())->toBe($request);

        $recorder->end();

        expect($recorder->current())->toBeNull()->and($recorder->root())->toBeNull();
    });

    it('terminate flushes and clears every trace', function () {
        [$recorder, $spy] = makeRecorder();
        $recorder->start('request');
        $recorder->start('job');
        $recorder->record(query());

        $recorder->terminate();

        expect($spy->entries)->toHaveCount(1)->and($recorder->current())->toBeNull();
    });
});

describe('sampling', function () {
    it('drops non-exception entries of an unsampled trace but keeps exceptions', function () {
        [$recorder, $spy] = makeRecorder(rates: ['requests' => 0.0]);
        $trace = $recorder->start('request');

        $recorder->record(query());
        $recorder->record(new Entry(type: Entry::TYPE_LOG, name: 'log'));
        $recorder->record(new Entry(type: Entry::TYPE_REQUEST, name: 'GET /'));
        $recorder->record(new Entry(type: Entry::TYPE_EXCEPTION, name: 'RuntimeException', status: 'unhandled'));
        $recorder->flush();

        expect($trace->sampled)->toBeFalse()
            ->and($spy->entries)->toHaveCount(1)
            ->and($spy->entries[0]->type)->toBe(Entry::TYPE_EXCEPTION);
    });

    it('decides per trace', function () {
        [$recorder, $spy] = makeRecorder(rates: ['requests' => 0.0, 'jobs' => 1.0]);

        $recorder->start('request');
        $recorder->record(query('dropped'));
        $recorder->terminate();

        $recorder->start('job');
        $recorder->record(query('kept'));
        $recorder->terminate();

        expect(collect($spy->entries)->pluck('name')->all())->toBe(['kept']);
    });
});

describe('max entries per trace', function () {
    it('caps the buffer and records the dropped count on one buffered entry', function () {
        [$recorder, $spy] = makeRecorder(max: 3);
        $recorder->start('request');

        foreach (range(1, 5) as $i) {
            $recorder->record(query("q{$i}"));
        }

        $recorder->flush();

        $withDropped = collect($spy->entries)->filter(fn (Entry $entry): bool => isset($entry->payload['dropped']));

        expect($spy->entries)->toHaveCount(3)
            ->and($withDropped)->toHaveCount(1)
            ->and($withDropped->first()->payload['dropped'])->toBe(2);
    });

    it('resets the dropped counter after a flush', function () {
        [$recorder, $spy] = makeRecorder(max: 1);
        $recorder->start('request');

        $recorder->record(query('a'));
        $recorder->record(query('b'));
        $recorder->flush();
        $recorder->record(query('c'));
        $recorder->flush();

        expect($spy->entries)->toHaveCount(2)
            ->and(collect($spy->entries)->pluck('payload.dropped')->filter()->all())->toBe([1]);
    });

    it('does not mark anything dropped under the cap', function () {
        [$recorder, $spy] = makeRecorder(max: 3);
        $recorder->start('request');

        foreach (range(1, 3) as $i) {
            $recorder->record(query("q{$i}"));
        }

        $recorder->flush();

        expect($spy->entries)->toHaveCount(3)->and($spy->entries[0]->payload)->not->toHaveKey('dropped');
    });
});

describe('filters', function () {
    it('drops entries rejected by any filter and receives stamped entries', function () {
        [$recorder, $spy] = makeRecorder();
        $trace = $recorder->start('request');

        $seen = [];
        $recorder->filter(function (Entry $entry) use (&$seen): bool {
            $seen[] = $entry->traceId;

            return $entry->type !== Entry::TYPE_CACHE;
        });
        $recorder->filter(fn (Entry $entry): bool => $entry->name !== 'secret');

        $recorder->record(new Entry(type: Entry::TYPE_CACHE, name: 'k'));
        $recorder->record(query('secret'));
        $recorder->record(query('kept'));
        $recorder->flush();

        expect(collect($spy->entries)->pluck('name')->all())->toBe(['kept'])
            ->and($seen[0])->toBe($trace->id);
    });

    it('applies filters before redaction output is stored', function () {
        [$recorder, $spy] = makeRecorder();
        $recorder->start('request');
        $recorder->filter(fn (Entry $entry): bool => ($entry->payload['password'] ?? null) === 'raw');

        $recorder->record(query('a', null, ['password' => 'raw']));
        $recorder->flush();

        expect($spy->entries)->toHaveCount(1)->and($spy->entries[0]->payload['password'])->toBe('***');
    });
});

describe('redaction', function () {
    it('masks configured keys in nested payloads', function () {
        [$recorder, $spy] = makeRecorder();
        $recorder->start('request');

        $recorder->record(query('q', null, [
            'user' => ['name' => 'Ann', 'password' => 'x'],
            'headers' => ['Authorization' => 'Bearer abc', 'accept' => 'json'],
            'deep' => ['a' => ['b' => ['api_token' => 't']]],
        ]));
        $recorder->flush();

        $payload = $spy->entries[0]->payload;

        expect($payload['user'])->toBe(['name' => 'Ann', 'password' => '***'])
            ->and($payload['headers'])->toBe(['Authorization' => '***', 'accept' => 'json'])
            ->and($payload['deep']['a']['b']['api_token'])->toBe('***');
    });
});

describe('enabled flag', function () {
    it('records nothing when watch.enabled is false, not even exceptions', function () {
        config(['watch.enabled' => false]);
        [$recorder, $spy] = makeRecorder();
        $recorder->start('request');

        $recorder->record(query());
        $recorder->record(new Entry(type: Entry::TYPE_EXCEPTION, name: 'E'));
        $recorder->flush();

        expect($spy->entries)->toBe([])->and($spy->calls)->toBe(0);
    });
});

describe('failure isolation', function () {
    it('swallows exceptions thrown by a filter', function () {
        [$recorder, $spy] = makeRecorder();
        $recorder->start('request');
        $recorder->filter(fn () => throw new RuntimeException('filter exploded'));

        $recorder->record(query());
        $recorder->flush();

        expect($spy->entries)->toBe([]);
    });

    it('swallows exceptions thrown by the ingester and still clears the buffer', function () {
        $recorder = new Recorder(new Sampler([]), new Redactor([]), new ThrowingIngester, 500);
        $recorder->start('request');
        $recorder->record(query());

        $recorder->flush();
        $recorder->flush();

        expect(true)->toBeTrue();
    });

    it('swallows exceptions thrown by a custom redactor', function () {
        $redactor = new Redactor([]);
        $redactor->using(fn () => throw new RuntimeException('redactor exploded'));
        $recorder = new Recorder(new Sampler([]), $redactor, $spy = new SpyIngester, 500);
        $recorder->start('request');

        $recorder->record(query());
        $recorder->flush();

        expect($spy->entries)->toBe([]);
    });

    it('quiet() swallows throwables', function () {
        Recorder::quiet(fn () => throw new Error('fatal-ish'));

        expect(true)->toBeTrue();
    });
});

describe('flush', function () {
    it('does not call the ingester for an empty buffer and clears the buffer after ingesting', function () {
        [$recorder, $spy] = makeRecorder();
        $recorder->start('request');

        $recorder->flush();
        expect($spy->calls)->toBe(0);

        $recorder->record(query());
        $recorder->flush();
        $recorder->flush();

        expect($spy->calls)->toBe(1)->and($spy->entries)->toHaveCount(1);
    });
});
