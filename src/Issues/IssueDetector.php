<?php

namespace Kalahroudi\Watch\Issues;

use Throwable;
use Illuminate\Support\Facades\Cache;
use Kalahroudi\Watch\Issues\Events\IssueOpened;
use Kalahroudi\Watch\Issues\Events\IssueRegressed;
use Kalahroudi\Watch\Recorder\Entry;
use Kalahroudi\Watch\Recorder\Recorder;
use Kalahroudi\Watch\Storage\Models\Issue;

final class IssueDetector
{
    private const USER_SAMPLE_LIMIT = 100;

    /**
     * @param  list<Entry>  $entries
     */
    public function detect(array $entries): void
    {
        try {
            // Watch's own bookkeeping (issue rows, sampled user ids) never
            // lands in the host's trace.
            Recorder::withoutRecording(function () use ($entries): void {
                $this->run($entries);
            });
        } catch (Throwable $e) {
            if (config('watch.debug', false)) {
                error_log('[watch] issue detection failed: '.get_class($e).': '.$e->getMessage());
            }
        }
    }

    /**
     * @param  list<Entry>  $entries
     */
    private function run(array $entries): void
    {
        $rootNames = $this->rootNames($entries);
        $queriesByTrace = [];

        foreach ($entries as $entry) {
            match ($entry->type) {
                Entry::TYPE_EXCEPTION => $this->exceptionIssue($entry),
                Entry::TYPE_REQUEST => $this->requestIssue($entry),
                Entry::TYPE_JOB => $this->jobIssue($entry),
                Entry::TYPE_QUERY => $this->slowQueryIssue($entry),
                default => null,
            };

            if ($entry->type === Entry::TYPE_QUERY && $entry->traceId !== null) {
                $queriesByTrace[$entry->traceId][] = $entry;
            }
        }

        foreach ($queriesByTrace as $traceId => $queries) {
            $this->nPlusOneIssues($rootNames[$traceId] ?? '', $queries);
        }
    }

    /**
     * Map of trace id to the name of the entry that carries the trace
     * (request route, job class, command, scheduled task).
     *
     * @param  list<Entry>  $entries
     * @return array<string, string>
     */
    private function rootNames(array $entries): array
    {
        $names = [];

        foreach ($entries as $entry) {
            if ($entry->traceId === null || $entry->status === 'queued') {
                continue;
            }

            if (in_array($entry->type, [Entry::TYPE_REQUEST, Entry::TYPE_JOB, Entry::TYPE_COMMAND, Entry::TYPE_SCHEDULED_TASK], true)) {
                $names[$entry->traceId] ??= $entry->name;
            }
        }

        return $names;
    }

    private function exceptionIssue(Entry $entry): void
    {
        $class = $entry->name;
        $file = (string) ($entry->payload['file'] ?? '');
        $line = (int) ($entry->payload['line'] ?? 0);
        $message = (string) ($entry->payload['message'] ?? '');

        $this->openOrUpdate(
            type: 'exception',
            fingerprint: Fingerprint::exception($class, $file, $line),
            title: mb_substr($class.($message === '' ? '' : ': '.$message), 0, 255),
            priority: $entry->status === 'unhandled' ? 'high' : 'medium',
            entry: $entry,
        );
    }

    private function requestIssue(Entry $entry): void
    {
        $durationMs = $entry->durationMs;

        if ($durationMs === null) {
            return;
        }

        $thresholdMs = (int) (config('watch.thresholds.routes', [])[$entry->name] ?? config('watch.thresholds.request', 1000));

        if ($durationMs < $thresholdMs) {
            return;
        }

        $this->openOrUpdate(
            type: 'performance',
            fingerprint: Fingerprint::performance($entry->name),
            title: mb_substr($entry->name.' took '.round($durationMs).'ms (threshold '.$thresholdMs.'ms)', 0, 255),
            priority: $durationMs >= $thresholdMs * 2 ? 'high' : 'medium',
            entry: $entry,
        );
    }

    private function jobIssue(Entry $entry): void
    {
        if ($entry->status !== 'failed') {
            return;
        }

        $message = (string) ($entry->payload['message'] ?? '');

        $this->openOrUpdate(
            type: 'job',
            fingerprint: Fingerprint::job($entry->name),
            title: mb_substr('Job '.$entry->name.' failed'.($message === '' ? '' : ': '.$message), 0, 255),
            priority: 'high',
            entry: $entry,
        );
    }

    private function slowQueryIssue(Entry $entry): void
    {
        $durationMs = $entry->durationMs;

        if ($durationMs === null || $durationMs < (float) config('watch.thresholds.query', 1000)) {
            return;
        }

        $this->openOrUpdate(
            type: 'query',
            fingerprint: Fingerprint::slowQuery($entry->groupHash ?? sha1('query|'.$entry->name)),
            title: mb_substr('Slow query ('.round($durationMs).'ms): '.$entry->name, 0, 255),
            priority: $durationMs >= (float) config('watch.thresholds.query', 1000) * 2 ? 'high' : 'medium',
            entry: $entry,
        );
    }

    /**
     * @param  list<Entry>  $queries
     */
    private function nPlusOneIssues(string $rootName, array $queries): void
    {
        $threshold = max(2, (int) config('watch.thresholds.n_plus_one', 10));

        $counts = [];

        foreach ($queries as $query) {
            $hash = $query->groupHash ?? sha1('query|'.$query->name);
            $counts[$hash]['entries'] ??= [];
            $counts[$hash]['entries'][] = $query;
        }

        foreach ($counts as $hash => $group) {
            /** @var list<Entry> $repeats */
            $repeats = $group['entries'];

            if (count($repeats) < $threshold) {
                continue;
            }

            $this->openOrUpdate(
                type: 'query',
                fingerprint: Fingerprint::nPlusOne($hash, $rootName),
                title: mb_substr('Possible N+1: '.$repeats[0]->name.' ran '.count($repeats).' times'.($rootName === '' ? '' : ' in '.$rootName), 0, 255),
                priority: count($repeats) >= $threshold * 2 ? 'high' : 'medium',
                entry: $repeats[0],
            );
        }
    }

    private function openOrUpdate(string $type, string $fingerprint, string $title, string $priority, Entry $entry): void
    {
        $nowMs = (int) round(microtime(true) * 1000);

        $issue = Issue::query()->where('fingerprint', $fingerprint)->first();

        if ($issue === null) {
            $issue = new Issue([
                'type' => $type,
                'fingerprint' => $fingerprint,
                'title' => $title,
                'status' => 'open',
                'priority' => $priority,
                'first_seen_at' => $nowMs,
                'last_seen_at' => $nowMs,
                'occurrences' => 1,
                'users' => 0,
                'last_trace_id' => $entry->traceId,
            ]);

            $issue->number = $this->nextNumber();
            $issue->save();

            $this->bumpUsers($issue, $entry);
            $issue->save();

            event(new IssueOpened($issue));

            return;
        }

        $regressed = $issue->status === 'resolved';

        if ($regressed) {
            $issue->status = 'open';
            $issue->resolved_at = null;
        }

        $issue->occurrences++;
        $issue->last_seen_at = $nowMs;
        $issue->last_trace_id = $entry->traceId ?? $issue->last_trace_id;

        $this->bumpUsers($issue, $entry);

        $issue->save();

        if ($regressed) {
            event(new IssueRegressed($issue));
        }
    }

    private function nextNumber(): int
    {
        return (int) Issue::query()->getConnection()->transaction(function (): int {
            return (int) Issue::query()->lockForUpdate()->max('number');
        }) + 1;
    }

    private function bumpUsers(Issue $issue, Entry $entry): void
    {
        $userId = $entry->userId;

        if ($userId === null) {
            return;
        }

        $key = 'watch:issue-users:'.$issue->fingerprint;
        $known = array_values((array) Cache::get($key, []));

        if (in_array($userId, $known, true)) {
            return;
        }

        $known[] = $userId;

        Cache::put($key, array_slice($known, -self::USER_SAMPLE_LIMIT), now()->addDay());

        $issue->users++;
    }
}
