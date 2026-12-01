<?php

namespace Kalahroudi\Watch\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Kalahroudi\Watch\Storage\Metrics;

final class GetMetrics implements Tool
{
    public function description(): string
    {
        return 'Get the aggregated Watch metrics for a time window (1h, 24h, 7d or 30d): '
            .'request counts and p95 latency, exceptions, job throughput and failure rate, '
            .'affected users, routes over their latency threshold, queues, scheduled tasks '
            .'and AI usage — each with the delta versus the previous window. Returns compact JSON.';
    }

    public function handle(Request $request): string
    {
        $data = $request->validate([
            'window' => ['nullable', 'string', 'in:1h,24h,7d,30d'],
        ]);

        return (string) json_encode(
            app(Metrics::class)->summary($data['window'] ?? '24h'),
            JSON_UNESCAPED_UNICODE,
        );
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'window' => $schema->string()->enum(['1h', '24h', '7d', '30d'])->description('The time window, default 24h.'),
        ];
    }
}
