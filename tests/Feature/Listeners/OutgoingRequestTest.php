<?php

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

it('BUG: records an outgoing request as METHOD host/path with its status and duration', function () {
    Http::fake(['api.example.com/*' => Http::response('{"ok":true}', 200)]);

    $traceId = trace();
    Http::get('https://api.example.com/v1/users?page=2');
    terminateWatch();

    $row = watchEvents('outgoing_request')->first();

    expect($row)->not->toBeNull()
        ->and($row->name)->toBe('GET api.example.com/v1/users')
        ->and($row->status)->toBe('200')
        ->and($row->trace_id)->toBe($traceId)
        ->and($row->duration_ms)->toBeFloat()->toBeGreaterThanOrEqual(0.0)
        ->and($row->payload['url'])->toBe('https://api.example.com/v1/users?page=2');
});

it('BUG: records error responses with their HTTP status', function () {
    Http::fake(['api.example.com/*' => Http::response('nope', 503)]);

    trace();
    Http::post('https://api.example.com/v1/orders', ['a' => 1]);
    terminateWatch();

    $row = watchEvents('outgoing_request')->first();

    expect($row->name)->toBe('POST api.example.com/v1/orders')->and($row->status)->toBe('503');
});

it('BUG: records a failed connection with status "failed" and the message', function () {
    Http::fake(['bad.example.com/*' => Http::failedConnection('could not resolve host')]);

    trace();

    try {
        Http::get('https://bad.example.com/down');
    } catch (ConnectionException) {
    }

    terminateWatch();

    $row = watchEvents('outgoing_request')->first();

    expect($row)->not->toBeNull()
        ->and($row->name)->toBe('GET bad.example.com/down')
        ->and($row->status)->toBe('failed')
        ->and($row->payload['message'])->toContain('could not resolve host');
});

it('BUG: records one row per outgoing request', function () {
    Http::fake(['*' => Http::response('ok')]);

    trace();
    Http::get('https://a.example.com/one');
    Http::get('https://b.example.com/two');
    terminateWatch();

    expect(watchEvents('outgoing_request')->pluck('name')->all())->toBe(['GET a.example.com/one', 'GET b.example.com/two']);
});

it('does not break the host http call', function () {
    Http::fake(['*' => Http::response('body', 200)]);

    $response = Http::get('https://a.example.com/one');

    expect($response->body())->toBe('body');
});
