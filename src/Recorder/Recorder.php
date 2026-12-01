<?php

namespace Kalahroudi\Watch\Recorder;

use Closure;
use Throwable;
use Kalahroudi\Watch\Ingest\Ingester;

final class Recorder
{
    /**
     * The entry carrying the trace's own lifecycle (its root entry) starts
     * at offset 0; the schedule trace records scheduled_task entries.
     */
    private const SCHEDULE_TRACE_TYPE = 'schedule';

    /** @var list<Trace> */
    private array $traces = [];

    /** @var list<Entry> */
    private array $buffer = [];

    private int $dropped = 0;

    /**
     * When true, nothing is recorded for the current trace (Watch's own
     * dashboard requests), not even exceptions.
     */
    private bool $suppressed = false;

    /** Depth of active withoutRecording() scopes. */
    private static int $withoutRecording = 0;

    /**
     * The most recently ended trace. A failed job's exception is reported
     * after the job trace has ended, so it would otherwise lose the trace id.
     */
    private ?Trace $lastEnded = null;

    /** @var list<Closure(Entry): bool> */
    private array $filters = [];

    private ?Closure $userResolver = null;

    /**
     * @param  list<Entry>  $entries
     */
    public function __construct(
        private readonly Sampler $sampler,
        private readonly Redactor $redactor,
        private readonly Ingester $ingester,
        private readonly int $maxEntries = 500,
    ) {}

    public function start(string $type): Trace
    {
        $trace = Trace::start($type, $this->sampler->shouldSample($type));
        $this->traces[] = $trace;

        return $trace;
    }

    /**
     * Disable recording for the current trace entirely (Watch monitoring
     * itself). Reset when the trace terminates.
     */
    public function suppress(): void
    {
        $this->suppressed = true;
    }

    public function end(): void
    {
        $trace = array_pop($this->traces);

        if ($trace !== null) {
            $this->lastEnded = $trace;
        }
    }

    public function current(): ?Trace
    {
        return $this->traces === [] ? null : $this->traces[array_key_last($this->traces)];
    }

    /**
     * The trace entries are stamped against: the bottom-most non-command
     * trace (a sync job inside a request stays in the request trace, a
     * queued job processed by a worker is its own trace even though the
     * long-running queue:work command is on the stack), falling back to
     * the bottom-most trace.
     */
    public function root(): ?Trace
    {
        foreach ($this->traces as $trace) {
            if ($trace->type !== 'command') {
                return $trace;
            }
        }

        return $this->traces[0] ?? null;
    }

    public function filter(Closure $callback): void
    {
        $this->filters[] = $callback;
    }

    public function resolveUserUsing(Closure $callback): void
    {
        $this->userResolver = $callback;
    }

    public function record(Entry $entry): void
    {
        try {
            if (! config('watch.enabled', true)) {
                return;
            }

            if (self::$withoutRecording > 0) {
                return;
            }

            $entry = $this->stamp($entry);

            if ($this->suppressed) {
                return;
            }

            $root = $this->root();

            if ($root !== null && ! $root->sampled && $entry->type !== Entry::TYPE_EXCEPTION) {
                return;
            }

            foreach ($this->filters as $filter) {
                if (! $filter($entry)) {
                    return;
                }
            }

            $entry = $this->redactor->redact($entry);

            if (count($this->buffer) >= $this->maxEntries) {
                $this->dropped++;

                return;
            }

            $this->buffer[] = $entry;
        } catch (Throwable $e) {
            $this->debug($e);
        }
    }

    public function flush(): void
    {
        try {
            if ($this->dropped > 0 && $this->buffer !== []) {
                $rootEntry = $this->buffer[0];
                $this->buffer[0] = $rootEntry->with([
                    'payload' => [...$rootEntry->payload, 'dropped' => $this->dropped],
                ]);
            }

            $entries = $this->buffer;
            $this->buffer = [];
            $this->dropped = 0;

            if ($entries !== []) {
                $this->ingester->ingest($entries);
            }
        } catch (Throwable $e) {
            $this->debug($e);
        }
    }

    public function terminate(): void
    {
        $this->flush();
        $this->traces = [];
        $this->suppressed = false;
        $this->lastEnded = null;
    }

    /**
     * Run the callback, swallowing any Throwable so recording can never
     * break the host app. Reports to error_log only when watch.debug.
     */
    public static function quiet(callable $callback): void
    {
        try {
            $callback();
        } catch (Throwable $e) {
            if (config('watch.debug', false)) {
                error_log('[watch] '.get_class($e).': '.$e->getMessage());
            }
        }
    }

    /**
     * Run the callback without recording anything — used for Watch's own
     * bookkeeping (storage writes, issue detection, alerting, AI runs) so
     * it never lands in the host's trace.
     */
    public static function withoutRecording(callable $callback): mixed
    {
        self::$withoutRecording++;

        try {
            return $callback();
        } finally {
            self::$withoutRecording--;
        }
    }

    private function stamp(Entry $entry): Entry
    {
        $root = $this->root();

        // No trace is active: the entry most likely belongs to the trace
        // that just ended (a failed job's exception reported after end()).
        if ($root === null && $entry->type === Entry::TYPE_EXCEPTION) {
            $root = $this->lastEnded;
        }

        $offsetMs = $entry->offsetMs;

        if ($offsetMs === null && $root !== null) {
            $offsetMs = $this->isRootEntry($entry, $root)
                ? 0.0
                : $this->startOffsetMs($entry, $root->elapsedMs());
        }

        return $entry->with([
            'traceId' => $entry->traceId ?? $root?->id,
            'offsetMs' => $offsetMs,
            'userId' => $entry->userId ?? $this->resolveUserId(),
            'server' => $entry->server ?? (string) config('watch.server', ''),
            'deploy' => $entry->deploy ?? config('watch.deploy'),
            'occurredAt' => $entry->occurredAt ?? (int) round(microtime(true) * 1000),
            'groupHash' => $entry->groupHash ?? sha1($entry->type.'|'.$entry->name),
        ]);
    }

    private function isRootEntry(Entry $entry, Trace $root): bool
    {
        return $entry->type === $root->type
            || ($root->type === self::SCHEDULE_TRACE_TYPE && $entry->type === Entry::TYPE_SCHEDULED_TASK);
    }

    private function startOffsetMs(Entry $entry, float $elapsedMs): float
    {
        if ($entry->durationMs === null) {
            return $elapsedMs;
        }

        return max(0.0, $elapsedMs - $entry->durationMs);
    }

    private function resolveUserId(): ?string
    {
        try {
            $id = ($this->userResolver ?? fn (): int|string|null => auth()->id())();

            return $id === null ? null : (string) $id;
        } catch (Throwable) {
            return null;
        }
    }

    private function debug(Throwable $e): void
    {
        if (config('watch.debug', false)) {
            error_log('[watch] '.get_class($e).': '.$e->getMessage());
        }
    }
}
