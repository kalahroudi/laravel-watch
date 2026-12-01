<?php

namespace Kalahroudi\Watch\Console;

use Illuminate\Console\Command;
use Kalahroudi\Watch\Ai\Ai;
use Kalahroudi\Watch\Ai\Triage;
use Kalahroudi\Watch\Storage\Models\Issue;

final class TriageCommand extends Command
{
    protected $signature = 'watch:triage
        {issue : The issue number, e.g. 7 or WATCH-7}';

    protected $description = 'Run the AI triage agent for an issue and store the analysis';

    public function handle(Triage $triage): int
    {
        if (! Ai::enabled()) {
            $this->info('Watch AI features are disabled (install laravel/ai or enable watch.ai).');

            return self::SUCCESS;
        }

        $number = (int) preg_replace('/\D/', '', (string) $this->argument('issue'));

        $issue = Issue::query()->where('number', $number)->first();

        if ($issue === null) {
            $this->error("Issue [{$number}] not found.");

            return self::FAILURE;
        }

        $analysis = $triage->analyse($issue);

        if ($analysis === null) {
            $this->info('Watch AI features are disabled.');

            return self::SUCCESS;
        }

        $this->info($issue->displayNumber().': '.$issue->title);
        $this->line('Root cause: '.$analysis['root_cause']);
        $this->line('Fix: '.$analysis['fix']);
        $this->line('Confidence: '.$analysis['confidence'].' (model: '.$analysis['model'].')');

        return self::SUCCESS;
    }
}
