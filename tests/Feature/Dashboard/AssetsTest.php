<?php

afterEach(function () {
    app()['env'] = 'testing';
});

it('serves watch.css as text/css', function () {
    $response = $this->get('/watch/watch.css')->assertOk();

    expect($response->headers->get('Content-Type'))->toStartWith('text/css')->toContain('charset=utf-8');
});

it('serves watch.js as javascript', function () {
    $response = $this->get('/watch/watch.js')->assertOk();

    expect($response->headers->get('Content-Type'))->toStartWith('application/javascript')->toContain('charset=utf-8');
});

it('serves the dist files byte for byte', function (string $file) {
    $response = $this->get('/watch/'.$file)->assertOk();

    expect(file_get_contents($response->baseResponse->getFile()->getPathname()))
        ->toBe(file_get_contents(dirname(__DIR__, 3).'/resources/dist/'.$file));
})->with(['watch.css', 'watch.js']);

it('caches the assets for a year as public and immutable', function (string $file) {
    $cacheControl = (string) $this->get('/watch/'.$file)->assertOk()->headers->get('Cache-Control');

    expect($cacheControl)->toContain('max-age=31536000')
        ->and($cacheControl)->toContain('s-maxage=31536000')
        ->and($cacheControl)->toContain('public')
        ->and($cacheControl)->toContain('immutable');
})->with(['watch.css', 'watch.js']);

it('sends an ETag so caches can revalidate', function (string $file) {
    expect($this->get('/watch/'.$file)->assertOk()->headers->get('ETag'))->not->toBeEmpty();
})->with(['watch.css', 'watch.js']);

it('serves the assets without passing the dashboard gate', function (string $file) {
    app()['env'] = 'production';

    $this->get('/watch/'.$file)->assertOk();
})->with(['watch.css', 'watch.js']);

it('links the assets from the layout using their named routes', function () {
    app()['env'] = 'local';

    $this->get('/watch')
        ->assertSee('<link rel="stylesheet" href="'.route('watch.css').'">', false)
        ->assertSee('<script src="'.route('watch.js').'" defer></script>', false);

    expect(route('watch.css', absolute: false))->toBe('/watch/watch.css')
        ->and(route('watch.js', absolute: false))->toBe('/watch/watch.js');
});

it('does not serve other files from the dist directory', function (string $path) {
    $this->get('/watch/'.$path)->assertNotFound();
})->with(['../config/watch.php', 'secret.css', 'watch.css.map']);

it('only serves the assets via GET', function () {
    $this->post('/watch/watch.css')->assertStatus(405);
});
