<?php

use Kalahroudi\Watch\Recorder\Entry;
use Kalahroudi\Watch\Recorder\Redactor;

function redacted(array $payload, array $keys = ['password', 'token', 'authorization', 'api_key']): array
{
    return (new Redactor($keys))->redact(new Entry(type: 'log', name: 'x', payload: $payload))->payload;
}

it('masks sensitive keys at any depth', function () {
    $payload = redacted([
        'user' => ['name' => 'Ann', 'password' => 'hunter2', 'profile' => ['api_key' => 'k']],
        'list' => [['token' => 'a'], ['token' => 'b', 'ok' => 1]],
        'plain' => 'value',
    ]);

    expect($payload['user']['name'])->toBe('Ann')
        ->and($payload['user']['password'])->toBe('***')
        ->and($payload['user']['profile']['api_key'])->toBe('***')
        ->and($payload['list'][0]['token'])->toBe('***')
        ->and($payload['list'][1])->toBe(['token' => '***', 'ok' => 1])
        ->and($payload['plain'])->toBe('value');
});

it('matches keys case-insensitively as substrings', function () {
    $payload = redacted(['X-Authorization-Header' => 'a', 'USER_PASSWORD' => 'b', 'harmless' => 'c']);

    expect($payload)->toBe(['X-Authorization-Header' => '***', 'USER_PASSWORD' => '***', 'harmless' => 'c']);
});

it('replaces an entire sensitive subtree', function () {
    expect(redacted(['token' => ['a' => 1, 'b' => 2]]))->toBe(['token' => '***']);
});

it('is a no-op without keys', function () {
    expect(redacted(['password' => 'x'], []))->toBe(['password' => 'x']);
});

it('handles list payloads with integer keys', function () {
    expect(redacted(['a', 'b', ['password' => 'x']]))->toBe(['a', 'b', ['password' => '***']]);
});

it('runs custom redactors after the default masking', function () {
    $redactor = new Redactor(['password']);
    $redactor->using(fn (Entry $entry): Entry => $entry->with(['name' => strtoupper($entry->name)]));
    $redactor->using(fn (Entry $entry): Entry => $entry->with(['payload' => [...$entry->payload, 'seen' => $entry->payload['password']]]));

    $result = $redactor->redact(new Entry(type: 'log', name: 'abc', payload: ['password' => 'x']));

    expect($result->name)->toBe('ABC')->and($result->payload)->toBe(['password' => '***', 'seen' => '***']);
});
