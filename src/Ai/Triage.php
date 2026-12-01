<?php

namespace Kalahroudi\Watch\Ai;

use Kalahroudi\Watch\Ai\Agents\TriageAgent;
use Kalahroudi\Watch\Recorder\Entry;
use Kalahroudi\Watch\Recorder\Recorder;
use Kalahroudi\Watch\Storage\Models\Event;
use Kalahroudi\Watch\Storage\Models\Issue;

final class Triage
{
    /**
     * Run the TriageAgent for the issue and store the structured
     * analysis on watch_issues.ai_analysis. Returns null when Watch's
     * AI features are disabled.
     */
    public function analyse(Issue $issue): ?array
    {
        if (! Ai::enabled()) {
            return null;
        }

        $prompt = Recorder::withoutRecording(fn (): string => $this->prompt($issue));

        $response = (new TriageAgent)->prompt(
            $prompt,
            provider: config('watch.ai.provider'),
            model: config('watch.ai.model'),
        );

        $structured = property_exists($response, 'structured') && is_array($response->structured)
            ? $response->structured
            : [];

        $analysis = [
            'root_cause' => (string) ($structured['root_cause'] ?? ''),
            'fix' => (string) ($structured['fix'] ?? ''),
            'confidence' => (float) ($structured['confidence'] ?? 0),
            'model' => $response->meta->model,
            'input_tokens' => $response->usage->inputTokens,
            'output_tokens' => $response->usage->outputTokens,
        ];

        Recorder::withoutRecording(function () use ($issue, $analysis): void {
            $issue->ai_analysis = $analysis;
            $issue->save();
        });

        return $analysis;
    }

    private function prompt(Issue $issue): string
    {
        $parts = [
            'Issue: '.$issue->displayNumber().' ['.$issue->type.', priority '.$issue->priority.'] '.$issue->title,
            'Status: '.$issue->status.', occurrences: '.$issue->occurrences.', affected users: '.$issue->users,
        ];

        $traceId = $issue->last_trace_id;

        if (is_string($traceId) && $traceId !== '') {
            $exception = Event::query()
                ->where('trace_id', $traceId)
                ->where('type', Entry::TYPE_EXCEPTION)
                ->orderByDesc('occurred_at')
                ->first(['payload', 'status']);

            if ($exception !== null) {
                $parts[] = 'Latest exception ('.$exception->status."):\n".$this->exception($exception->payload ?? []);
            }

            $queries = Event::query()
                ->where('trace_id', $traceId)
                ->where('type', Entry::TYPE_QUERY)
                ->orderBy('offset_ms')
                ->limit(20)
                ->get(['name', 'duration_ms']);

            if ($queries->isNotEmpty()) {
                $parts[] = "Queries in the trace:\n".(string) $queries->map(fn (Event $query): array => [
                    'sql' => $query->name,
                    'ms' => $query->duration_ms,
                ])->toJson(JSON_UNESCAPED_UNICODE);
            }

            $root = Event::query()
                ->where('trace_id', $traceId)
                ->whereIn('type', [Entry::TYPE_REQUEST, Entry::TYPE_JOB, Entry::TYPE_COMMAND, Entry::TYPE_SCHEDULED_TASK])
                ->orderBy('offset_ms')
                ->first(['name', 'payload']);

            if ($root !== null) {
                $parts[] = "Sample payload of ".mb_substr($root->name, 0, 255).":\n"
                    .(string) json_encode($root->payload ?? [], JSON_UNESCAPED_UNICODE);
            }
        }

        return implode("\n\n", $parts);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function exception(array $payload): string
    {
        $lines = [
            ($payload['message'] ?? '').' at '.($payload['file'] ?? '?').':'.($payload['line'] ?? '?'),
            'Stack frames:',
        ];

        foreach (array_slice((array) ($payload['trace'] ?? []), 0, 15) as $frame) {
            $frame = (array) $frame;

            $lines[] = ($frame['class'] ?? '').':'.($frame['function'] ?? '')
                .' '.($frame['file'] ?? '?').':'.($frame['line'] ?? '?')
                .(empty($frame['is_app']) ? '' : ' [app]');
        }

        return implode("\n", $lines);
    }
}
