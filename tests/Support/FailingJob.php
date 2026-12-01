<?php

namespace Kalahroudi\Watch\Tests\Support;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use RuntimeException;

final class FailingJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;

    public int $tries = 1;

    public function handle(): void
    {
        throw new RuntimeException('job went wrong');
    }
}
