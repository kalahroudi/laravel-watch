<?php

namespace Kalahroudi\Watch\Ingest;

use Throwable;
use Kalahroudi\Watch\Broadcasting\EventsIngested;
use Kalahroudi\Watch\Issues\IssueDetector;
use Kalahroudi\Watch\Recorder\Entry;
use Kalahroudi\Watch\Recorder\Recorder;
use Kalahroudi\Watch\Storage\Models\Event;

final class Pipeline
{
    public function __construct(private readonly IssueDetector $detector) {}

    /**
     * @param  list<Entry>  $entries
     */
    public function process(array $entries): void
    {
        try {
            Recorder::withoutRecording(function () use ($entries): void {
                $rows = [];

                foreach ($entries as $entry) {
                    $rows[] = $this->toRow($entry);
                }

                foreach (array_chunk($rows, 200) as $chunk) {
                    Event::query()->insert($chunk);
                }

                $this->detector->detect($entries);

                if (config('watch.broadcast', true)) {
                    event(new EventsIngested($this->counts($entries)));
                }
            });
        } catch (Throwable $e) {
            $this->debug($e);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function toRow(Entry $entry): array
    {
        return [
            'trace_id' => $entry->traceId,
            'type' => $entry->type,
            'name' => mb_substr($entry->name, 0, 255),
            'group_hash' => $entry->groupHash ?? sha1($entry->type.'|'.$entry->name),
            'status' => $entry->status,
            'duration_ms' => $entry->durationMs,
            'offset_ms' => $entry->offsetMs,
            'user_id' => $entry->userId,
            'server' => $entry->server ?? '',
            'deploy' => $entry->deploy,
            'payload' => $this->encode($entry->payload),
            'occurred_at' => $entry->occurredAt ?? (int) round(microtime(true) * 1000),
        ];
    }

    /**
     * @param  array<array-key, mixed>  $payload
     */
    private function encode(array $payload): string
    {
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        return $json === false ? '{}' : $json;
    }

    /**
     * @param  list<Entry>  $entries
     * @return array<string, int>
     */
    private function counts(array $entries): array
    {
        $counts = [];

        foreach ($entries as $entry) {
            $counts[$entry->type] = ($counts[$entry->type] ?? 0) + 1;
        }

        return $counts;
    }

    private function debug(Throwable $e): void
    {
        if (config('watch.debug', false)) {
            error_log('[watch] '.get_class($e).': '.$e->getMessage());
        }
    }
}
