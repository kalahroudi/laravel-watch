<?php

namespace Kalahroudi\Watch\Console;

use Illuminate\Console\Command;

final class InstallCommand extends Command
{
    protected $signature = 'watch:install';

    protected $description = 'Install Watch: publish the config and migrations and print next steps';

    public function handle(): int
    {
        $this->call('vendor:publish', ['--tag' => 'watch-config', '--force' => true]);
        $this->call('vendor:publish', ['--tag' => 'watch-migrations', '--force' => true]);

        $this->info('Watch installed. Next steps:');

        foreach ([
            'Run `php artisan migrate` to create the watch tables.',
            'Define the `viewWatch` gate to control who can open /'.config('watch.path', 'watch').'.',
            'Optional: install `laravel/reverb` and configure Echo for live dashboard updates.',
            'Optional: when using the spool ingest driver, run `php artisan watch:agent` as a long-running process.',
            'Ensure the scheduler runs (`php artisan schedule:work`) so daily pruning and digests execute.',
        ] as $step) {
            $this->line('  - '.$step);
        }

        return self::SUCCESS;
    }
}
