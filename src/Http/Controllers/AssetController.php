<?php

namespace Kalahroudi\Watch\Http\Controllers;

use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class AssetController
{
    private const TYPES = [
        'watch.css' => 'text/css',
        'watch.js' => 'application/javascript',
    ];

    public function css(): BinaryFileResponse
    {
        return $this->serve('watch.css');
    }

    public function js(): BinaryFileResponse
    {
        return $this->serve('watch.js');
    }

    private function serve(string $file): BinaryFileResponse
    {
        $dist = realpath(__DIR__.'/../../../resources/dist');

        if ($dist === false) {
            abort(404);
        }

        $path = realpath($dist.\DIRECTORY_SEPARATOR.$file);

        if ($path === false || ! str_starts_with($path, $dist.\DIRECTORY_SEPARATOR)) {
            abort(404);
        }

        $response = new BinaryFileResponse($path);

        $response->headers->set('Content-Type', self::TYPES[$file].'; charset=utf-8');
        $response->setAutoEtag();
        $response->setMaxAge(31_536_000);
        $response->setSharedMaxAge(31_536_000);
        $response->setImmutable();

        return $response;
    }
}
