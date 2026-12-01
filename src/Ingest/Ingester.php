<?php

namespace Kalahroudi\Watch\Ingest;

use Kalahroudi\Watch\Recorder\Entry;

interface Ingester
{
    /**
     * @param  list<Entry>  $entries
     */
    public function ingest(array $entries): void;
}
