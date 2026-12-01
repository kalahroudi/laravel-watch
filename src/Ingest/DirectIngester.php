<?php

namespace Kalahroudi\Watch\Ingest;

use Kalahroudi\Watch\Recorder\Entry;

final class DirectIngester implements Ingester
{
    public function __construct(private readonly Pipeline $pipeline) {}

    public function ingest(array $entries): void
    {
        foreach (array_chunk($entries, 200) as $chunk) {
            $this->pipeline->process($chunk);
        }
    }
}
