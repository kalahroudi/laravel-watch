<?php

use Kalahroudi\Watch\Issues\Fingerprint;

it('produces a 40 char sha1', function () {
    expect(Fingerprint::exception('A', '/f.php', 10))->toMatch('/^[a-f0-9]{40}$/');
});

it('is deterministic and sensitive to every part', function () {
    $base = Fingerprint::exception('A', '/f.php', 10);

    expect(Fingerprint::exception('A', '/f.php', 10))->toBe($base)
        ->and(Fingerprint::exception('B', '/f.php', 10))->not->toBe($base)
        ->and(Fingerprint::exception('A', '/g.php', 10))->not->toBe($base)
        ->and(Fingerprint::exception('A', '/f.php', 11))->not->toBe($base);
});

it('namespaces fingerprints by issue kind', function () {
    $fingerprints = [
        Fingerprint::performance('GET x'),
        Fingerprint::job('GET x'),
        Fingerprint::slowQuery('GET x'),
        Fingerprint::nPlusOne('GET x', ''),
    ];

    expect(array_unique($fingerprints))->toHaveCount(4);
});

it('separates n+1 fingerprints by root name', function () {
    expect(Fingerprint::nPlusOne('hash', 'GET a'))->not->toBe(Fingerprint::nPlusOne('hash', 'GET b'));
});
