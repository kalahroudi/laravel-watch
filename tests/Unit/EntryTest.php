<?php

use Kalahroudi\Watch\Recorder\Entry;

it('round-trips through toArray and fromArray', function () {
    $entry = new Entry(
        type: Entry::TYPE_QUERY,
        name: 'select 1',
        status: '200',
        durationMs: 1.5,
        payload: ['a' => ['b' => 1]],
        groupHash: 'abc',
        traceId: '01TRACE',
        offsetMs: 2.5,
        userId: '7',
        server: 'srv',
        deploy: 'v1',
        occurredAt: 1_700_000_000_000,
    );

    $copy = Entry::fromArray($entry->toArray());

    expect($copy->toArray())->toBe($entry->toArray());
});

it('applies defaults when hydrating from a partial array', function () {
    $entry = Entry::fromArray(['name' => 'x']);

    expect($entry->type)->toBe('unknown')
        ->and($entry->name)->toBe('x')
        ->and($entry->status)->toBeNull()
        ->and($entry->durationMs)->toBeNull()
        ->and($entry->payload)->toBe([])
        ->and($entry->occurredAt)->toBeNull();
});

it('with() returns a modified copy and leaves the original untouched', function () {
    $entry = new Entry(type: 'log', name: 'hello', payload: ['a' => 1]);

    $copy = $entry->with(['name' => 'changed', 'payload' => ['b' => 2]]);

    expect($copy)->not->toBe($entry)
        ->and($copy->name)->toBe('changed')
        ->and($copy->payload)->toBe(['b' => 2])
        ->and($copy->type)->toBe('log')
        ->and($entry->name)->toBe('hello')
        ->and($entry->payload)->toBe(['a' => 1]);
});

it('lists every event type from the schema', function () {
    expect(Entry::TYPES)->toEqualCanonicalizing([
        'request', 'query', 'job', 'cache', 'mail', 'notification', 'outgoing_request',
        'command', 'scheduled_task', 'log', 'exception', 'ai',
    ]);
});
