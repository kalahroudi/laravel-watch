<?php

namespace Kalahroudi\Watch\Tests\Support;

use Kalahroudi\Watch\Ingest\Ingester;
use Kalahroudi\Watch\Recorder\Entry;

final class SpyIngester implements Ingester
{
    /** @var list<Entry> */
    public array $entries = [];

    public int $calls = 0;

    public function ingest(array $entries): void
    {
        $this->calls++;

        array_push($this->entries, ...$entries);
    }
}
