<?php

namespace Kalahroudi\Watch\Console;

use Illuminate\Console\Command;
use Kalahroudi\Watch\Ai\Agents\DigestAgent;
use Kalahroudi\Watch\Ai\Ai;
use Kalahroudi\Watch\Recorder\Recorder;
use Kalahroudi\Watch\Storage\Metrics;
use Kalahroudi\Watch\Storage\Models\Insight;
use Kalahroudi\Watch\Storage\Models\Issue;

final class DigestCommand extends Command
{
    protected $signature = 'watch:digest
        {--period=24h : The window to digest (1h, 24h, 7d, 30d)}';

    protected $description = 'Generate an AI health digest for a time window and store it as an insight';

    public function handle(Metrics $metrics): int
    {
        if (! Ai::enabled()) {
            $this->info('Watch AI features are disabled (install laravel/ai or enable watch.ai).');

            return self::SUCCESS;
        }

        $period = (string) $this->option('period');

        $prompt = Recorder::withoutRecording(fn (): string => (string) json_encode([
            'summary' => $metrics->summary($period),
            'routes_over_threshold' => $metrics->routesOverThreshold($period),
            'top_issues' => Issue::query()
                ->where('status', 'open')
                ->orderByDesc('last_seen_at')
                ->limit(10)
                ->get(['number', 'type', 'title', 'status', 'priority', 'occurrences', 'users', 'last_seen_at']),
            'failing_jobs' => $metrics->queues($period),
            'ai_usage' => $metrics->aiUsage($period),
        ], JSON_UNESCAPED_UNICODE));

        $response = (new DigestAgent)->prompt(
            $prompt,
            provider: config('watch.ai.provider'),
            model: config('watch.ai.model'),
        );

        $body = trim((string) $response->text);

        Recorder::withoutRecording(fn (): Insight => Insight::create([
            'kind' => 'digest',
            'title' => 'Health digest ('.$period.')',
            'body' => $body,
            'meta' => [
                'window' => $period,
                'model' => $response->meta->model,
                'input_tokens' => $response->usage->inputTokens,
                'output_tokens' => $response->usage->outputTokens,
            ],
        ]));

        $this->info($body);

        return self::SUCCESS;
    }
}
