<?php

namespace Kalahroudi\Watch\Tests\Support;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;

final class RecordingJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;

    public function handle(): void
    {
        Cache::get('job-cache-key');
    }
}
