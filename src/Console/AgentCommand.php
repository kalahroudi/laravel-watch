<?php

namespace Kalahroudi\Watch\Console;

use Illuminate\Console\Command;
use RuntimeException;
use Throwable;
use Kalahroudi\Watch\Ingest\Pipeline;
use Kalahroudi\Watch\Recorder\Entry;

final class AgentCommand extends Command
{
    protected $signature = 'watch:agent
        {--once : Process the spool once and exit}
        {--sleep=1 : Seconds to sleep between passes}';

    protected $description = 'Consume the Watch spool files and persist their entries';

    public function handle(Pipeline $pipeline): int
    {
        $directory = storage_path('watch/spool');

        if (! is_dir($directory)) {
            $this->info('No spool directory at '.$directory.'; nothing to do.');

            return self::SUCCESS;
        }

        $stop = false;

        if (function_exists('pcntl_signal')) {
            pcntl_async_signals(true);

            $stopSignal = function () use (&$stop): void {
                $stop = true;
            };

            pcntl_signal(SIGTERM, $stopSignal);
            pcntl_signal(SIGINT, $stopSignal);
        }

        $sleep = max(0, (int) $this->option('sleep'));

        do {
            $this->drain($pipeline, $directory);

            if ($this->option('once') || $stop) {
                break;
            }

            if ($sleep > 0) {
                sleep($sleep);
            }
        } while (true);

        return self::SUCCESS;
    }

    private function drain(Pipeline $pipeline, string $directory): void
    {
        foreach (glob($directory.'/*.ndjson') ?: [] as $file) {
            $claimed = $file.'.processing';

            if (! @rename($file, $claimed)) {
                continue;
            }

            try {
                $this->processFile($pipeline, $claimed);

                @unlink($claimed);
            } catch (Throwable $e) {
                if (config('watch.debug', false)) {
                    error_log('[watch] failed to process spool file '.$claimed.': '.$e->getMessage());
                }

                $this->error('Failed to process '.$claimed.'; discarding.');

                @unlink($claimed);
            }
        }
    }

    private function processFile(Pipeline $pipeline, string $file): void
    {
        $handle = fopen($file, 'r');

        if ($handle === false) {
            throw new RuntimeException("Could not open spool file [{$file}].");
        }

        try {
            $chunk = [];

            while (($line = fgets($handle)) !== false) {
                $line = trim($line);

                if ($line === '') {
                    continue;
                }

                $data = json_decode($line, true);

                if (! is_array($data)) {
                    continue;
                }

                $chunk[] = Entry::fromArray($data);

                if (count($chunk) >= 200) {
                    $pipeline->process($chunk);
                    $chunk = [];
                }
            }

            if ($chunk !== []) {
                $pipeline->process($chunk);
            }
        } finally {
            fclose($handle);
        }
    }
}
