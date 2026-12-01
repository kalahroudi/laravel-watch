<?php

namespace Kalahroudi\Watch\Tests\Support;

use Kalahroudi\Watch\Ingest\Ingester;
use RuntimeException;

final class ThrowingIngester implements Ingester
{
    public function ingest(array $entries): void
    {
        throw new RuntimeException('ingester exploded');
    }
}
