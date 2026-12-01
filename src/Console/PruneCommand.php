<?php

namespace Kalahroudi\Watch\Console;

use Illuminate\Console\Command;
use Kalahroudi\Watch\Storage\Models\Event;

final class PruneCommand extends Command
{
    protected $signature = 'watch:prune
        {--days= : Number of days of events to keep (defaults to config)}';

    protected $description = 'Delete Watch events older than the retention window';

    public function handle(): int
    {
        $days = (int) ($this->option('days') ?: config('watch.retention_days', 14));

        if ($days <= 0) {
            $this->error('The retention window must be a positive number of days.');

            return self::FAILURE;
        }

        $cutoff = (int) round(microtime(true) * 1000) - $days * 86400 * 1000;

        $deleted = 0;

        do {
            $ids = Event::query()
                ->where('occurred_at', '<', $cutoff)
                ->limit(1000)
                ->pluck('id');

            if ($ids->isEmpty()) {
                break;
            }

            $count = Event::query()->whereIn('id', $ids)->delete();

            if ($count === 0) {
                break;
            }

            $deleted += $count;
        } while (true);

        $this->info("Deleted {$deleted} watch events older than {$days} days.");

        return self::SUCCESS;
    }
}
