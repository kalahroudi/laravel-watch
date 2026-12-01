<?php

use Illuminate\Support\Facades\Cache;

it('records hit, miss, write and forget with the key as name and the store in the payload', function () {
    trace();

    Cache::get('user:1');
    Cache::put('user:1', 'a', 60);
    Cache::get('user:1');
    Cache::forget('user:1');
    terminateWatch();

    $rows = watchEvents('cache')->where('name', 'user:1')->values();

    expect($rows->pluck('status')->all())->toBe(['miss', 'write', 'hit', 'forget'])
        ->and($rows->every(fn ($row) => $row->payload['store'] === 'array'))->toBeTrue()
        ->and($rows->every(fn ($row) => $row->group_hash === sha1('cache|user:1')))->toBeTrue()
        ->and($rows->pluck('trace_id')->unique())->toHaveCount(1);
});

it('records the remember pattern as miss followed by write', function () {
    trace();

    Cache::remember('expensive', 60, fn () => 1);
    Cache::remember('expensive', 60, fn () => 1);
    terminateWatch();

    expect(watchEvents('cache')->where('name', 'expensive')->pluck('status')->all())->toBe(['miss', 'write', 'hit']);
});

it('records one entry per key for multi-key reads', function () {
    trace();

    Cache::many(['a', 'b']);
    terminateWatch();

    expect(watchEvents('cache')->whereIn('name', ['a', 'b'])->pluck('status')->all())->toBe(['miss', 'miss']);
});

it('BUG: does not record watch\'s own bookkeeping cache keys (issue users / alert throttle) in the host trace', function () {
    $entries = [entry('exception', RuntimeException::class, [
        'status' => 'unhandled',
        'userId' => '5',
        'payload' => ['message' => 'x', 'file' => '/a.php', 'line' => 1],
    ])];

    trace();
    app(\Kalahroudi\Watch\Ingest\Pipeline::class)->process($entries);
    terminateWatch();

    $own = watchEvents('cache')->filter(fn ($row) => str_starts_with($row->name, 'watch:'));

    expect($own)->toHaveCount(0);
});
