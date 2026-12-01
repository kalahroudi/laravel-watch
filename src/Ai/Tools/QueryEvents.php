<?php

namespace Kalahroudi\Watch\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Kalahroudi\Watch\Recorder\Entry;
use Kalahroudi\Watch\Storage\Metrics;
use Kalahroudi\Watch\Storage\Models\Event;

final class QueryEvents implements Tool
{
    private const MAX_ROWS = 50;

    public function description(): string
    {
        return 'Query recent Watch events. Filter by event type, name substring, status and time range. '
            .'Optionally set group_by to "name" to aggregate rows per name with count, average, p95 and failure rate. '
            .'Returns compact JSON.';
    }

    public function handle(Request $request): string
    {
        $data = $request->validate([
            'type' => ['nullable', 'string', 'in:'.implode(',', Entry::TYPES)],
            'name' => ['nullable', 'string'],
            'status' => ['nullable', 'string'],
            'since_minutes' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_ROWS],
            'group_by' => ['nullable', 'string', 'in:name'],
        ]);

        $query = Event::query();

        if (isset($data['type'])) {
            $query->where('type', $data['type']);
        }

        if (isset($data['name']) && $data['name'] !== '') {
            // Wildcards are matched literally; the escape character is bound
            // separately so the ESCAPE clause works on sqlite, mysql and pgsql.
            $literal = str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $data['name']);
            $query->whereRaw('name like ? escape ?', ['%'.$literal.'%', '\\']);
        }

        if (isset($data['status'])) {
            $query->where('status', $data['status']);
        }

        if (isset($data['since_minutes'])) {
            $query->where('occurred_at', '>=', (int) round(microtime(true) * 1000) - ((int) $data['since_minutes'] * 60000));
        }

        if (($data['group_by'] ?? null) === 'name') {
            return $this->grouped($query);
        }

        $rows = $query
            ->orderByDesc('occurred_at')
            ->limit((int) ($data['limit'] ?? self::MAX_ROWS))
            ->get(['id', 'trace_id', 'type', 'name', 'group_hash', 'status', 'duration_ms', 'offset_ms', 'occurred_at']);

        return (string) $rows->map(fn (Event $row): array => [
            'id' => $row->id,
            'trace_id' => $row->trace_id,
            'type' => $row->type,
            'name' => $row->name,
            'status' => $row->status,
            'duration_ms' => $row->duration_ms,
            'occurred_at' => $row->occurred_at,
        ])->toJson(JSON_UNESCAPED_UNICODE);
    }

    private function grouped($query): string
    {
        $rows = $query->orderByDesc('occurred_at')->limit(5000)->get(['name', 'type', 'status', 'duration_ms']);

        $groups = [];

        foreach ($rows as $row) {
            $group = $groups[$row->name] ??= ['name' => $row->name, 'count' => 0, 'durations' => [], 'failures' => 0];

            $group['count']++;
            $group['durations'][] = (float) $row->duration_ms;

            if (Metrics::isFailure($row->type ?? null, $row->status)) {
                $group['failures']++;
            }

            $groups[$row->name] = $group;
        }

        return (string) collect($groups)
            ->map(fn (array $group): array => [
                'name' => $group['name'],
                'count' => $group['count'],
                'avg_ms' => round(array_sum($group['durations']) / max(1, count($group['durations'])), 2),
                'p95_ms' => Metrics::p95($group['durations']),
                'failures' => $group['failures'],
            ])
            ->sortByDesc('count')
            ->take(self::MAX_ROWS)
            ->values()
            ->toJson(JSON_UNESCAPED_UNICODE);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'type' => $schema->string()->enum(Entry::TYPES)->description('Event type filter.'),
            'name' => $schema->string()->description('Name substring filter.'),
            'status' => $schema->string()->description('Exact status filter, e.g. 200, failed, processed, unhandled.'),
            'since_minutes' => $schema->integer()->description('Only include events from the last N minutes.'),
            'limit' => $schema->integer()->description('Maximum number of rows, 1-50, default 50. Ignored when group_by is used.'),
            'group_by' => $schema->string()->enum(['name'])->description('Set to "name" to aggregate rows per name with count/avg/p95/failures.'),
        ];
    }
}
