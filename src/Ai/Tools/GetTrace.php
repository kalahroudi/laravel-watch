<?php

namespace Kalahroudi\Watch\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Kalahroudi\Watch\Storage\Models\Event;

final class GetTrace implements Tool
{
    private const MAX_ROWS = 50;

    public function description(): string
    {
        return 'Get the ordered entries of a single Watch trace (a request, job, command or scheduled task run) '
            .'by its trace_id: every query, log, exception, cache and sub-event with timing offsets. Returns compact JSON.';
    }

    public function handle(Request $request): string
    {
        $data = $request->validate([
            'trace_id' => ['required', 'string', 'max:26'],
        ]);

        $events = Event::query()
            ->where('trace_id', $data['trace_id'])
            ->orderBy('offset_ms')
            ->orderBy('id')
            ->get(['id', 'type', 'name', 'status', 'duration_ms', 'offset_ms', 'occurred_at', 'payload']);

        $summary = $events
            ->filter(fn (Event $event): bool => in_array($event->type, ['request', 'job', 'command', 'scheduled_task'], true))
            ->first();

        return (string) collect([
            'trace_id' => $data['trace_id'],
            'total_entries' => $events->count(),
            'summary' => $summary === null ? null : [
                'name' => $summary->name,
                'status' => $summary->status,
                'duration_ms' => $summary->duration_ms,
            ],
            'entries' => $events->take(self::MAX_ROWS)->map(fn (Event $event): array => [
                'type' => $event->type,
                'name' => $event->name,
                'status' => $event->status,
                'duration_ms' => $event->duration_ms,
                'offset_ms' => $event->offset_ms,
                'payload' => $event->type === 'exception' ? $event->payload : null,
            ])->all(),
        ])->toJson(JSON_UNESCAPED_UNICODE);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'trace_id' => $schema->string()->description('The trace_id (ULID) to inspect.')->required(),
        ];
    }
}
